<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusChangedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Order business process: checkout (COD), state machine, and the automated
 * inventory/payment/notification side effects of every transition.
 */
class OrderService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AlertService $alerts,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * Price and validate a cart without placing an order. Prices always come from the
     * database, never from the client.
     *
     * @param  list<array{item_id:int,quantity:int}>  $lines
     */
    public function quote(array $lines, ?int $excludeOrderId = null, bool $lock = false): array
    {
        $merged = [];
        foreach ($lines as $line) {
            $id = (int) $line['item_id'];
            $merged[$id] = ($merged[$id] ?? 0) + (int) $line['quantity'];
        }
        ksort($merged);

        $query = Item::query()->whereIn('id', array_keys($merged));
        if ($lock) {
            $query->lockForUpdate(); // serialise concurrent checkouts on the same items
        }
        $items = $query->get()->keyBy('id');

        $result = [];
        $problems = [];
        $subtotal = 0.0;
        $max = config('beautyflow.max_quantity_per_line');

        foreach ($merged as $id => $qty) {
            $item = $items->get($id);
            if (! $item || ! $item->status) {
                $problems[] = ['item_id' => $id, 'message' => 'This product is no longer available.', 'available' => 0];

                continue;
            }
            $available = $this->inventory->availableToPromise($id, $excludeOrderId);
            if ($qty > $max) {
                $problems[] = ['item_id' => $id, 'message' => "You can order at most {$max} units of {$item->item_name}.", 'available' => min($available, $max)];
            } elseif ($available < $qty) {
                $problems[] = ['item_id' => $id, 'message' => $available > 0 ? "Only {$available} units of {$item->item_name} are available." : "{$item->item_name} is out of stock.", 'available' => $available];
            }
            $lineTotal = round((float) $item->list_price * $qty, 2);
            $subtotal += $lineTotal;
            $result[] = [
                'item' => $item,
                'item_id' => $id,
                'item_name' => $item->item_name,
                'unit_price' => (float) $item->list_price,
                'quantity' => $qty,
                'line_total' => $lineTotal,
                'available' => $available,
            ];
        }

        $subtotal = round($subtotal, 2);
        $shipping = $this->shippingFee($subtotal);

        return [
            'lines' => $result,
            'problems' => $problems,
            'subtotal' => $subtotal,
            'shipping_fee' => $shipping,
            'total' => round($subtotal + $shipping, 2),
        ];
    }

    public function shippingFee(float $subtotal): float
    {
        if ($subtotal <= 0) {
            return 0.0;
        }

        return $subtotal >= config('beautyflow.free_shipping_threshold') ? 0.0 : (float) config('beautyflow.shipping_fee');
    }

    /** Place a Cash-on-Delivery order. */
    public function place(User $user, array $lines, array $shipping, ?string $notes = null): Order
    {
        $order = DB::transaction(function () use ($user, $lines, $shipping, $notes) {
            $quote = $this->quote($lines, null, true);

            if ($quote['problems']) {
                throw new BusinessRuleException('Some items in your cart are unavailable.', 422, ['problems' => $quote['problems']]);
            }
            if (! $quote['lines']) {
                throw new BusinessRuleException('Your cart is empty.');
            }

            $order = Order::create([
                'order_number' => $this->numbers->nextOrderNumber(),
                'user_id' => $user->id,
                'customer_id' => $user->customer?->id,
                'status' => OrderStatus::Pending,
                'payment_method' => 'COD',
                'payment_status' => 'pending',
                'subtotal' => $quote['subtotal'],
                'shipping_fee' => $quote['shipping_fee'],
                'total' => $quote['total'],
                'shipping_name' => $shipping['name'],
                'shipping_phone' => $shipping['phone'],
                'shipping_address' => $shipping['address'],
                'shipping_city' => $shipping['city'],
                'shipping_postal_code' => $shipping['postal_code'] ?? null,
                'notes' => $notes,
            ]);

            foreach ($quote['lines'] as $line) {
                $order->items()->create([
                    'item_id' => $line['item_id'],
                    'item_name' => $line['item']->item_name,
                    'item_code' => $line['item']->item_code,
                    'unit_price' => $line['unit_price'],
                    'unit_cost' => (float) ($line['item']->avg_price ?: $line['item']->cost_price),
                    'quantity' => $line['quantity'],
                    'line_total' => $line['line_total'],
                ]);
            }

            $order->payment()->create(['amount' => $quote['total'], 'method' => 'COD', 'status' => 'pending']);
            $order->histories()->create(['from_status' => null, 'to_status' => OrderStatus::Pending->value, 'note' => 'Order placed (Cash on Delivery)', 'changed_by' => $user->id]);

            return $order;
        });

        $user->notify(new OrderPlacedNotification($order));
        Notification::send(User::admins()->get(), new NewOrderNotification($order));

        return $order->load(['items', 'histories', 'payment']);
    }

    /** Move an order to a new status, applying all automated side effects atomically. */
    public function transition(Order $order, OrderStatus $to, ?User $actor, ?string $note = null, bool $restock = true): Order
    {
        [$order, $from] = DB::transaction(function () use ($order, $to, $actor, $note, $restock) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $order->status;

            if (! $from->canTransitionTo($to)) {
                throw new BusinessRuleException("An order that is {$from->value} cannot be changed to {$to->value}.");
            }

            $actorId = $actor?->id;
            $payment = $order->payment()->first();

            switch ($to) {
                case OrderStatus::Confirmed:
                    $this->inventory->allocateForOrder($order, $actorId);
                    $order->confirmed_at = now();
                    break;
                case OrderStatus::Shipped:
                    $order->shipped_at = now();
                    break;
                case OrderStatus::Delivered:
                    $order->delivered_at = now();
                    $order->payment_status = 'paid';
                    $payment?->update(['status' => 'paid', 'paid_at' => now()]);
                    break;
                case OrderStatus::Cancelled:
                    if ($from->holdsAllocatedStock()) {
                        $this->inventory->releaseOrder($order, StockMovementType::CancelIn, $actorId);
                    }
                    $order->cancelled_at = now();
                    $order->cancel_reason = $note;
                    $order->payment_status = 'cancelled';
                    $payment?->update(['status' => 'cancelled']);
                    break;
                case OrderStatus::Returned:
                    if ($restock) {
                        $this->inventory->releaseOrder($order, StockMovementType::ReturnIn, $actorId);
                    }
                    $order->payment_status = 'refunded';
                    $payment?->update(['status' => 'refunded']);
                    break;
                default:
                    break;
            }

            $order->status = $to;
            $order->save();
            $order->histories()->create([
                'from_status' => $from->value,
                'to_status' => $to->value,
                'note' => $note,
                'changed_by' => $actorId,
            ]);

            return [$order, $from];
        });

        // Real-time stock alerts for the affected items after stock moved.
        if (in_array($to, [OrderStatus::Confirmed, OrderStatus::Cancelled, OrderStatus::Returned], true)) {
            $this->alerts->checkStockLevels(Item::whereIn('id', $order->items()->pluck('item_id'))->get());
        }

        $order->loadMissing('user');
        $order->user?->notify(new OrderStatusChangedNotification($order, $from->value, $note));

        return $order->load(['items', 'histories', 'payment']);
    }

    public function cancelByCustomer(Order $order, User $customer, ?string $reason): Order
    {
        if ((int) $order->user_id !== (int) $customer->id) {
            throw new BusinessRuleException('Order not found.', 404);
        }
        if (! $order->status->customerCancellable()) {
            throw new BusinessRuleException('This order is already being processed and can no longer be cancelled. Please contact support.');
        }

        return $this->transition($order, OrderStatus::Cancelled, $customer, $reason ?: 'Cancelled by customer');
    }
}
