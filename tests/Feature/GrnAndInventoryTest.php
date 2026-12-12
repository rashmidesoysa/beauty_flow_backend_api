<?php

use App\Enums\StockAlertType;
use App\Models\Item;
use App\Models\StockAlert;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Notifications\StockAlertNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->admin = $this->actingAsAdmin();
    $this->supplier = Supplier::factory()->create(['currentBalance' => 0]);
});

function grnPayload(int $supplierId, array $lines, array $extra = []): array
{
    return array_merge([
        'supplier_id' => $supplierId,
        'supplier_invoice_no' => 'INV-1001',
        'expected_date' => now()->subDay()->toDateString(),
        'received_date' => now()->toDateString(),
        'items' => $lines,
    ], $extra);
}

it('posts a GRN, creating batches for accepted goods and updating stock automatically', function () {
    $item = Item::factory()->create(['reorder_level' => 5]);

    $res = $this->postJson('/api/admin/grn/create', grnPayload($this->supplier->id, [[
        'item_id' => $item->id, 'batch_number' => 'LOT-77', 'expiry_date' => now()->addYear()->toDateString(),
        'qty_received' => 50, 'qty_rejected' => 5, 'unit_cost' => 400,
    ]]))->assertCreated();

    expect($res->json('data.grn_number'))->toStartWith('GRN-'.now()->format('Ymd'))
        ->and($res->json('data.total_received'))->toBe(50)
        ->and($res->json('data.total_rejected'))->toBe(5)
        ->and($item->fresh()->stock_qty)->toBe(45)
        ->and(StockBatch::where('item_id', $item->id)->first()->batch_number)->toBe('LOT-77')
        ->and((float) $this->supplier->fresh()->currentBalance)->toBe(18000.0); // 45 * 400
});

it('requires expiry dates for expiry-tracked products and future dates only', function () {
    $item = Item::factory()->create(['track_expiry' => true]);

    $this->postJson('/api/admin/grn/create', grnPayload($this->supplier->id, [[
        'item_id' => $item->id, 'batch_number' => 'X', 'qty_received' => 5, 'unit_cost' => 10,
    ]]))->assertUnprocessable()->assertJsonPath('message', "Expiry date is required for {$item->item_name}.");

    $this->postJson('/api/admin/grn/create', grnPayload($this->supplier->id, [[
        'item_id' => $item->id, 'batch_number' => 'X', 'qty_received' => 5, 'unit_cost' => 10, 'expiry_date' => now()->subDay()->toDateString(),
    ]]))->assertUnprocessable()->assertJsonValidationErrors('items.0.expiry_date');

    expect($item->fresh()->stock_qty)->toBe(0);
});

it('rejects more rejected units than received and inactive suppliers', function () {
    $item = Item::factory()->create(['track_expiry' => false]);
    $this->postJson('/api/admin/grn/create', grnPayload($this->supplier->id, [[
        'item_id' => $item->id, 'batch_number' => 'X', 'qty_received' => 5, 'qty_rejected' => 6, 'unit_cost' => 10,
    ]]))->assertUnprocessable();

    $this->supplier->update(['is_active' => false]);
    $this->postJson('/api/admin/grn/create', grnPayload($this->supplier->id, [[
        'item_id' => $item->id, 'batch_number' => 'X', 'qty_received' => 5, 'unit_cost' => 10,
    ]]))->assertUnprocessable()->assertJsonPath('message', 'Cannot receive goods from an inactive supplier.');
});

it('raises a near-expiry alert when received goods expire within 30 days', function () {
    $item = Item::factory()->create(['reorder_level' => 1]);
    $this->postJson('/api/admin/grn/create', grnPayload($this->supplier->id, [[
        'item_id' => $item->id, 'batch_number' => 'SHORT', 'expiry_date' => now()->addDays(10)->toDateString(), 'qty_received' => 20, 'unit_cost' => 10,
    ]]))->assertCreated();

    expect(StockAlert::open()->where('type', StockAlertType::NearExpiry->value)->count())->toBe(1);
    Notification::assertSentTo($this->admin, StockAlertNotification::class);
});

it('shows GRN details with accepted quantities', function () {
    $item = Item::factory()->create(['track_expiry' => false]);
    $id = $this->postJson('/api/admin/grn/create', grnPayload($this->supplier->id, [[
        'item_id' => $item->id, 'batch_number' => 'A1', 'qty_received' => 10, 'qty_rejected' => 2, 'unit_cost' => 50,
    ]]))->json('data.id');

    $this->getJson("/api/admin/grn/{$id}")->assertOk()->assertJsonPath('data.items.0.qty_accepted', 8)->assertJsonPath('data.on_time', false);
    $this->getJson('/api/admin/grns')->assertOk()->assertJsonPath('meta.total', 1);
});

it('returns the inventory position with stock and expiry status', function () {
    $low = Item::factory()->create(['reorder_level' => 10]);
    stockUp($low, 3, '+5 days');
    Item::factory()->create(); // out of stock

    $res = $this->getJson('/api/admin/inventory')->assertOk();
    $row = collect($res->json('data'))->firstWhere('id', $low->id);

    expect($row['stock_status'])->toBe('LOW_STOCK')
        ->and($row['expiry_status'])->toBe('NEAR_EXPIRY')
        ->and($res->json('summary.out_of_stock'))->toBe(1);
    expect($this->getJson('/api/admin/inventory?status=LOW_STOCK')->json('data'))->toHaveCount(1);
});

it('adjusts stock with a mandatory reason and logs the movement', function () {
    $item = Item::factory()->create();
    stockUp($item, 10);

    $this->postJson('/api/admin/inventory/adjust', ['item_id' => $item->id, 'quantity' => -2])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson('/api/admin/inventory/adjust', ['item_id' => $item->id, 'quantity' => -2, 'reason' => 'Broken bottles'])->assertOk()->assertJsonPath('data.stock_qty', 8);

    $this->getJson("/api/admin/inventory/movements?item_id={$item->id}&type=ADJUST_OUT")->assertOk()->assertJsonPath('data.0.note', 'Broken bottles');
    $this->getJson("/api/admin/inventory/{$item->id}/batches")->assertOk()->assertJsonPath('data.0.qty_available', 8);
});

it('requires an expiry date when adding a new batch through adjustment', function () {
    $item = Item::factory()->create(['track_expiry' => true]);
    $this->postJson('/api/admin/inventory/adjust', ['item_id' => $item->id, 'quantity' => 5, 'reason' => 'Count'])
        ->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
});

it('runs the automated checks: writes off expired stock and raises alerts', function () {
    $item = Item::factory()->create(['reorder_level' => 2]);
    stockUp($item, 6, '-1 day');

    $this->postJson('/api/admin/inventory/run-checks')->assertOk()->assertJsonPath('data.expired_batches_written_off', 1);

    expect($item->fresh()->stock_qty)->toBe(0)
        ->and(StockAlert::open()->where('item_id', $item->id)->pluck('type')->map->value->sort()->values()->all())->toBe(['EXPIRED', 'OUT_OF_STOCK']);

    $alertId = StockAlert::open()->first()->id;
    $this->postJson("/api/admin/inventory/alerts/{$alertId}/resolve")->assertOk();
    $this->getJson('/api/admin/inventory/alerts?status=resolved')->assertOk()->assertJsonCount(1, 'data');
});

it('reconciles stock on demand', function () {
    $item = Item::factory()->create();
    stockUp($item, 4);
    $item->update(['stock_qty' => 1]);

    $this->postJson('/api/admin/inventory/reconcile')->assertOk()->assertJsonCount(1, 'data.discrepancies');
    $this->postJson('/api/admin/inventory/reconcile', ['fix' => true])->assertOk();
    $this->postJson('/api/admin/inventory/reconcile')->assertJsonPath('message', 'Stock is fully reconciled');
});

it('runs the scheduled artisan commands', function () {
    $item = Item::factory()->create();
    stockUp($item, 3, '-1 day');

    $this->artisan('inventory:check')->expectsOutputToContain('Expired batches written off: 1')->assertSuccessful();
    $this->artisan('inventory:reconcile')->expectsOutputToContain('fully reconciled')->assertSuccessful();
});
