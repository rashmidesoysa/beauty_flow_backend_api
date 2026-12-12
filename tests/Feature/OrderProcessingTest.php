<?php

use App\Models\Item;
use App\Models\Order;
use App\Models\StockAlert;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\NewOrderNotification;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusChangedNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    config(['beautyflow.shipping_fee' => 350, 'beautyflow.free_shipping_threshold' => 10000]);
    $this->admin = User::factory()->admin()->create();
    $this->customer = User::factory()->customer()->create();
});

function checkout($test, array $items, array $extra = [])
{
    return $test->postJson('/api/customer/orders', array_merge(['items' => $items, 'shipping' => shippingPayload()], $extra));
}

describe('checkout (Cash on Delivery)', function () {
    it('places a pending COD order priced by the server and notifies everyone', function () {
        $item = Item::factory()->create(['list_price' => 1200]);
        stockUp($item, 10);
        $this->actingAsCustomer($this->customer);

        $res = checkout($this, [['item_id' => $item->id, 'quantity' => 2, 'unit_price' => 1]])->assertCreated();

        expect($res->json('data.status'))->toBe('pending')
            ->and($res->json('data.payment_method'))->toBe('COD')
            ->and((float) $res->json('data.subtotal'))->toBe(2400.0)
            ->and((float) $res->json('data.shipping_fee'))->toBe(350.0)
            ->and((float) $res->json('data.total'))->toBe(2750.0)
            ->and($res->json('data.history.0.to_status'))->toBe('pending');

        // stock is NOT deducted until an admin confirms
        expect($item->fresh()->stock_qty)->toBe(10);
        Notification::assertSentTo($this->customer, OrderPlacedNotification::class);
        Notification::assertSentTo($this->admin, NewOrderNotification::class);
    });

    it('gives free shipping above the threshold', function () {
        $item = Item::factory()->create(['list_price' => 6000]);
        stockUp($item, 5);
        $this->actingAsCustomer($this->customer);

        expect((float) checkout($this, [['item_id' => $item->id, 'quantity' => 2]])->json('data.shipping_fee'))->toBe(0.0);
    });

    it('rejects orders that exceed available stock, listing the problem lines', function () {
        $item = Item::factory()->create();
        stockUp($item, 1);
        $this->actingAsCustomer($this->customer);

        checkout($this, [['item_id' => $item->id, 'quantity' => 2]])
            ->assertUnprocessable()
            ->assertJsonPath('context.problems.0.item_id', $item->id)
            ->assertJsonPath('context.problems.0.available', 1);
        expect(Order::count())->toBe(0);
    });

    it('prevents overselling by reserving stock for pending orders', function () {
        $item = Item::factory()->create();
        stockUp($item, 3);
        $this->actingAsCustomer($this->customer);
        checkout($this, [['item_id' => $item->id, 'quantity' => 2]])->assertCreated();

        $this->actingAsCustomer(User::factory()->customer()->create());
        checkout($this, [['item_id' => $item->id, 'quantity' => 2]])->assertUnprocessable();
        checkout($this, [['item_id' => $item->id, 'quantity' => 1]])->assertCreated();
    });

    it('rejects inactive products and validates shipping details', function () {
        $item = Item::factory()->inactive()->create();
        stockUp($item, 3);
        $this->actingAsCustomer($this->customer);

        checkout($this, [['item_id' => $item->id, 'quantity' => 1]])->assertUnprocessable();
        $this->postJson('/api/customer/orders', ['items' => [], 'shipping' => ['phone' => 'x']])
            ->assertUnprocessable()->assertJsonValidationErrors(['items', 'shipping.name', 'shipping.phone', 'shipping.address', 'shipping.city']);
    });

    it('requires a customer login to check out', function () {
        $this->postJson('/api/customer/orders', [])->assertUnauthorized();
    });
});

describe('order lifecycle', function () {
    beforeEach(function () {
        $this->item = Item::factory()->create(['list_price' => 1000, 'reorder_level' => 2]);
        $this->soon = stockUp($this->item, 3, '+40 days', 300, 'SOON');
        $this->late = stockUp($this->item, 10, '+300 days', 300, 'LATE');
        $this->actingAsCustomer($this->customer);
        $this->order = Order::where('order_number', checkout($this, [['item_id' => $this->item->id, 'quantity' => 5]])->json('data.order_number'))->first();
        $this->actingAsAdmin($this->admin);
    });

    $move = fn ($test, string $status, array $extra = []) => $test->postJson("/api/admin/order/{$test->order->id}/status", ['status' => $status] + $extra);

    it('deducts stock FEFO on confirmation and records the cost of goods', function () use ($move) {
        $move($this, 'confirmed')->assertOk()->assertJsonPath('data.status', 'confirmed');

        expect($this->soon->fresh()->qty_available)->toBe(0)
            ->and($this->late->fresh()->qty_available)->toBe(8)
            ->and($this->item->fresh()->stock_qty)->toBe(8)
            ->and((float) $this->order->items()->first()->unit_cost)->toBe(300.0);
        Notification::assertSentTo($this->customer, OrderStatusChangedNotification::class);
    });

    it('walks through the full happy path and marks COD as paid on delivery', function () use ($move) {
        foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
            $move($this, $status)->assertOk();
        }
        $order = $this->order->fresh(['payment', 'histories']);

        expect($order->payment_status)->toBe('paid')
            ->and($order->payment->status)->toBe('paid')
            ->and($order->delivered_at)->not->toBeNull()
            ->and($order->histories->pluck('to_status')->all())->toBe(['pending', 'confirmed', 'processing', 'shipped', 'delivered']);
    });

    it('rejects illegal transitions', function () use ($move) {
        $move($this, 'shipped')->assertUnprocessable()->assertJsonPath('message', 'An order that is pending cannot be changed to shipped.');
        $move($this, 'bogus')->assertUnprocessable();
    });

    it('requires a reason to cancel and restocks a confirmed order', function () use ($move) {
        $move($this, 'confirmed');
        $move($this, 'cancelled')->assertUnprocessable()->assertJsonValidationErrors('note');
        $move($this, 'cancelled', ['note' => 'Customer unreachable'])->assertOk();

        expect($this->item->fresh()->stock_qty)->toBe(13)
            ->and($this->soon->fresh()->qty_available)->toBe(3)
            ->and($this->order->fresh()->cancel_reason)->toBe('Customer unreachable');
    });

    it('restocks returned orders and marks the payment refunded', function () use ($move) {
        foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
            $move($this, $status);
        }
        $move($this, 'returned', ['note' => 'Allergic reaction'])->assertOk();

        expect($this->item->fresh()->stock_qty)->toBe(13)
            ->and($this->order->fresh()->payment_status)->toBe('refunded')
            ->and(StockMovement::where('type', 'RETURN_IN')->sum('quantity'))->toBe(5);
    });

    it('can record a return without restocking damaged goods', function () use ($move) {
        foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
            $move($this, $status);
        }
        $move($this, 'returned', ['note' => 'Damaged', 'restock' => false])->assertOk();
        expect($this->item->fresh()->stock_qty)->toBe(8);
    });

    it('raises a low-stock alert in real time when confirmation crosses the reorder level', function () use ($move) {
        $this->item->update(['reorder_level' => 9]);
        $move($this, 'confirmed');
        expect(StockAlert::open()->where('item_id', $this->item->id)->where('type', 'LOW_STOCK')->exists())->toBeTrue();
    });

    it('lists and filters orders for admins', function () {
        $this->getJson('/api/admin/orders?status=pending')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('status_counts.pending', 1);
        $this->getJson("/api/admin/orders?search={$this->order->order_number}")->assertJsonPath('data.0.id', $this->order->id);
        $this->getJson("/api/admin/order/{$this->order->id}")->assertOk()->assertJsonPath('data.allowed_transitions', ['confirmed', 'cancelled']);
    });
});

describe('customer order self-service', function () {
    beforeEach(function () {
        $this->item = Item::factory()->create();
        stockUp($this->item, 10);
        $this->actingAsCustomer($this->customer);
        $this->number = checkout($this, [['item_id' => $this->item->id, 'quantity' => 1]])->json('data.order_number');
    });

    it('shows the customer their own orders and tracking history', function () {
        $this->getJson('/api/customer/orders')->assertOk()->assertJsonPath('data.0.order_number', $this->number);
        $this->getJson("/api/customer/orders/{$this->number}")->assertOk()->assertJsonPath('data.can_cancel', true)->assertJsonMissingPath('data.items.0.unit_cost');
    });

    it('hides other customers\' orders', function () {
        $this->actingAsCustomer(User::factory()->customer()->create());
        $this->getJson("/api/customer/orders/{$this->number}")->assertNotFound();
        $this->postJson("/api/customer/orders/{$this->number}/cancel")->assertNotFound();
    });

    it('lets the customer cancel before processing but not after', function () {
        $this->postJson("/api/customer/orders/{$this->number}/cancel", ['reason' => 'Changed my mind'])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $number = checkout($this, [['item_id' => $this->item->id, 'quantity' => 1]])->json('data.order_number');
        $order = Order::where('order_number', $number)->first();
        $this->actingAsAdmin($this->admin);
        $this->postJson("/api/admin/order/{$order->id}/status", ['status' => 'confirmed']);
        $this->postJson("/api/admin/order/{$order->id}/status", ['status' => 'processing']);

        $this->actingAsCustomer($this->customer);
        $this->postJson("/api/customer/orders/{$number}/cancel")->assertUnprocessable();
    });
});
