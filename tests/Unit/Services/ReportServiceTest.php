<?php

use App\Enums\OrderStatus;
use App\Models\Grn;
use App\Models\Item;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ReportService;
use Carbon\CarbonImmutable;

it('aggregates revenue, cost and profit per day, excluding pending and cancelled orders', function () {
    $user = User::factory()->customer()->create();
    $item = Item::factory()->create();
    $make = function (OrderStatus $status, float $subtotal, int $qty, float $unitCost, string $when) use ($user, $item) {
        $o = Order::create([
            'order_number' => 'R-'.uniqid(), 'user_id' => $user->id, 'status' => $status, 'subtotal' => $subtotal,
            'shipping_fee' => 0, 'total' => $subtotal, 'shipping_name' => 'X', 'shipping_phone' => '0771234567',
            'shipping_address' => 'A', 'shipping_city' => 'C',
        ]);
        $o->forceFill(['created_at' => $when])->save();
        $o->items()->create(['item_id' => $item->id, 'item_name' => 'I', 'item_code' => 'C', 'unit_price' => $subtotal / $qty, 'unit_cost' => $unitCost, 'quantity' => $qty, 'line_total' => $subtotal]);
    };

    $today = CarbonImmutable::today();
    $make(OrderStatus::Delivered, 1000, 2, 300, $today->toDateTimeString());
    $make(OrderStatus::Confirmed, 500, 1, 200, $today->toDateTimeString());
    $make(OrderStatus::Pending, 9999, 1, 1, $today->toDateTimeString());
    $make(OrderStatus::Cancelled, 9999, 1, 1, $today->toDateTimeString());
    $make(OrderStatus::Delivered, 700, 1, 100, $today->subDay()->toDateTimeString());

    $report = app(ReportService::class)->sales($today->subDays(6), $today, 'day');

    $todayRow = collect($report['rows'])->firstWhere('period', $today->toDateString());
    expect($report['rows'])->toHaveCount(7)
        ->and($todayRow['orders'])->toBe(2)
        ->and($todayRow['revenue'])->toBe(1500.0)
        ->and($todayRow['cost'])->toBe(800.0)
        ->and($todayRow['gross_profit'])->toBe(700.0)
        ->and($report['totals']['revenue'])->toBe(2200.0);
});

it('scores suppliers on on-time delivery, defect rate and return frequency', function () {
    $supplier = Supplier::factory()->create();
    $admin = User::factory()->admin()->create();
    $grn = fn ($expected, $received, $qty, $rejected) => Grn::create([
        'grn_number' => 'G-'.uniqid(), 'supplier_id' => $supplier->id, 'expected_date' => $expected, 'received_date' => $received,
        'total_received' => $qty, 'total_rejected' => $rejected, 'total_amount' => 1000, 'created_by' => $admin->id,
    ]);
    $grn('2026-11-01', '2026-11-01', 100, 0);   // on time, clean
    $grn('2026-11-10', '2026-11-14', 100, 10);  // 4 days late, 10 rejected

    $row = app(ReportService::class)->supplierPerformance(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-12-31'))
        ->firstWhere('supplier_id', $supplier->id);

    expect($row['grn_count'])->toBe(2)
        ->and($row['on_time_rate'])->toBe(50.0)
        ->and($row['avg_delay_days'])->toBe(2.0)
        ->and($row['defect_rate'])->toBe(5.0)
        ->and($row['return_frequency'])->toBe(50.0)
        ->and($row['score'])->toBe(round(0.5 * 50 + 0.3 * 95 + 0.2 * 50, 1));
});
