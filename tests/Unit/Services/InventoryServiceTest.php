<?php

use App\Enums\OrderStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Item;
use App\Models\Order;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;

function makeOrderFor(Item $item, int $qty): Order
{
    $user = User::factory()->customer()->create();
    $order = Order::create([
        'order_number' => 'T-'.uniqid(), 'user_id' => $user->id, 'status' => OrderStatus::Pending,
        'subtotal' => 100, 'shipping_fee' => 0, 'total' => 100, 'shipping_name' => 'X', 'shipping_phone' => '0771234567',
        'shipping_address' => 'A', 'shipping_city' => 'C',
    ]);
    $order->items()->create(['item_id' => $item->id, 'item_name' => $item->item_name, 'item_code' => $item->item_code, 'unit_price' => 10, 'quantity' => $qty, 'line_total' => 10 * $qty]);

    return $order;
}

beforeEach(fn () => $this->inventory = app(InventoryService::class));

it('receives stock into a batch, updates the cached quantity and writes the ledger', function () {
    $item = Item::factory()->create(['cost_price' => 100, 'avg_price' => 100]);

    $batch = stockUp($item, 20, '+90 days', 120);

    expect($item->fresh()->stock_qty)->toBe(20)
        ->and($batch->qty_available)->toBe(20)
        ->and((float) $item->fresh()->avg_price)->toBe(120.0);

    $movement = StockMovement::first();
    expect($movement->type)->toBe(StockMovementType::GrnIn)
        ->and($movement->quantity)->toBe(20)
        ->and($movement->balance_after)->toBe(20);
});

it('computes a weighted average cost across receipts', function () {
    $item = Item::factory()->create(['cost_price' => 0, 'avg_price' => 0]);
    stockUp($item, 10, '+90 days', 100);
    stockUp($item, 10, '+90 days', 200);

    expect((float) $item->fresh()->avg_price)->toBe(150.0);
});

it('allocates first-expiry-first-out and never sells expired stock', function () {
    $item = Item::factory()->create();
    $expired = stockUp($item, 50, '-1 day', 100, 'EXPIRED');
    $late = stockUp($item, 10, '+200 days', 100, 'LATE');
    $soon = stockUp($item, 5, '+40 days', 100, 'SOON');

    $order = makeOrderFor($item, 8);
    $this->inventory->allocateForOrder($order, null);

    expect($soon->fresh()->qty_available)->toBe(0)
        ->and($late->fresh()->qty_available)->toBe(7)
        ->and($expired->fresh()->qty_available)->toBe(50)
        ->and($item->fresh()->stock_qty)->toBe(57);

    expect(StockMovement::where('type', StockMovementType::SaleOut->value)->sum('quantity'))->toBe(-8);
});

it('refuses to allocate more than the sellable quantity', function () {
    $item = Item::factory()->create();
    stockUp($item, 3);
    stockUp($item, 100, '-5 days'); // expired, must not count

    $this->inventory->allocateForOrder(makeOrderFor($item, 4), null);
})->throws(BusinessRuleException::class, 'Insufficient sellable stock');

it('releases an order back into the exact batches it came from', function () {
    $item = Item::factory()->create();
    $a = stockUp($item, 2, '+30 days', 100, 'A');
    $b = stockUp($item, 10, '+60 days', 100, 'B');
    $order = makeOrderFor($item, 5);
    $this->inventory->allocateForOrder($order, null);

    $this->inventory->releaseOrder($order, StockMovementType::CancelIn, null);

    expect($a->fresh()->qty_available)->toBe(2)
        ->and($b->fresh()->qty_available)->toBe(10)
        ->and($item->fresh()->stock_qty)->toBe(12)
        ->and(StockMovement::where('type', 'CANCEL_IN')->sum('quantity'))->toBe(5);
});

it('adjusts stock in and out with a reason', function () {
    $item = Item::factory()->create();
    stockUp($item, 10);

    $this->inventory->adjust($item, -4, 'Damaged in storage', null);
    expect($item->fresh()->stock_qty)->toBe(6);

    $this->inventory->adjust($item, 5, 'Found during stock count', null, null, ['expiry_date' => now()->addDays(100)->toDateString()]);
    expect($item->fresh()->stock_qty)->toBe(11)
        ->and(StockBatch::where('item_id', $item->id)->count())->toBe(2);
});

it('cannot adjust out more than is on hand', function () {
    $item = Item::factory()->create();
    stockUp($item, 2);
    $this->inventory->adjust($item, -3, 'Shrinkage', null);
})->throws(BusinessRuleException::class);

it('writes off expired batches', function () {
    $item = Item::factory()->create();
    stockUp($item, 7, '-2 days');
    stockUp($item, 3, '+20 days');

    $written = $this->inventory->writeOffExpired();

    expect($written)->toHaveCount(1)
        ->and($item->fresh()->stock_qty)->toBe(3)
        ->and(StockMovement::where('type', 'EXPIRED_OUT')->sum('quantity'))->toBe(-7);
});

it('reports and fixes drift between cache, batches and ledger', function () {
    $item = Item::factory()->create();
    stockUp($item, 10);
    $item->update(['stock_qty' => 99]); // simulate drift

    $found = $this->inventory->reconcile();
    expect($found)->toHaveCount(1)->and($found[0]['cached'])->toBe(99)->and($found[0]['batches'])->toBe(10);

    $this->inventory->reconcile(fix: true);
    expect($item->fresh()->stock_qty)->toBe(10)
        ->and($this->inventory->reconcile())->toBeEmpty();
});

it('subtracts pending reservations from available-to-promise', function () {
    $item = Item::factory()->create();
    stockUp($item, 10);
    makeOrderFor($item, 4); // pending

    expect($this->inventory->sellableQuantity($item->id))->toBe(10)
        ->and($this->inventory->reservedQuantity($item->id))->toBe(4)
        ->and($this->inventory->availableToPromise($item->id))->toBe(6);
});
