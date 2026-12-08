<?php

use App\Enums\StockAlertType;
use App\Models\Item;
use App\Models\StockAlert;
use App\Models\User;
use App\Notifications\StockAlertNotification;
use App\Services\AlertService;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->alerts = app(AlertService::class);
    $this->admin = User::factory()->admin()->create();
});

it('raises a low-stock alert once and notifies admins', function () {
    $item = Item::factory()->create(['reorder_level' => 5]);
    stockUp($item, 3);

    $this->alerts->checkStockLevels([$item->fresh()]);
    $this->alerts->checkStockLevels([$item->fresh()]); // no duplicate

    expect(StockAlert::open()->where('type', StockAlertType::LowStock->value)->count())->toBe(1);
    Notification::assertSentTo($this->admin, StockAlertNotification::class);
    Notification::assertSentToTimes($this->admin, StockAlertNotification::class, 1);
});

it('distinguishes out-of-stock from low stock and auto-resolves on restock', function () {
    $item = Item::factory()->create(['reorder_level' => 5]);
    $this->alerts->checkStockLevels([$item]);
    expect(StockAlert::open()->first()->type)->toBe(StockAlertType::OutOfStock);

    stockUp($item, 50);
    $this->alerts->checkStockLevels([$item->fresh()]);
    expect(StockAlert::open()->count())->toBe(0);
});

it('raises near-expiry alerts for batches inside the 30-day window only', function () {
    $item = Item::factory()->create();
    stockUp($item, 10, '+10 days', 100, 'SOON');
    stockUp($item, 10, '+60 days', 100, 'LATER');

    $raised = $this->alerts->checkExpiry();

    expect($raised)->toHaveCount(1)
        ->and($raised->first()->message)->toContain('SOON');
    expect($this->alerts->checkExpiry())->toHaveCount(0); // de-duplicated
});

it('ignores inactive products for low-stock alerts', function () {
    $item = Item::factory()->inactive()->create();
    expect($this->alerts->checkStockLevels([$item]))->toHaveCount(0);
});
