<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\StockAlertType;
use App\Models\Customer;
use App\Models\Grn;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockAlert;
use App\Models\StockBatch;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only analytics. Aggregation is done in PHP over date-bounded queries so it works
 * the same on SQL Server (production) and any other driver.
 */
class ReportService
{
    public function __construct(private readonly InventoryService $inventory) {}

    public function dashboard(): array
    {
        $today = CarbonImmutable::today();
        $monthStart = $today->startOfMonth();
        $revenue = OrderStatus::revenueStatuses();

        $salesSeries = $this->sales($today->subDays(29), $today, 'day');

        $statusCounts = Order::query()->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');

        return [
            'currency' => config('beautyflow.currency'),
            'kpis' => [
                'sales_today' => (float) Order::whereIn('status', $revenue)->where('created_at', '>=', $today)->sum('total'),
                'sales_month' => (float) Order::whereIn('status', $revenue)->where('created_at', '>=', $monthStart)->sum('total'),
                'orders_month' => Order::where('created_at', '>=', $monthStart)->count(),
                'pending_orders' => (int) ($statusCounts[OrderStatus::Pending->value] ?? 0),
                'customers' => Customer::count(),
                'active_products' => Item::active()->count(),
                'low_stock' => StockAlert::open()->whereIn('type', [StockAlertType::LowStock->value, StockAlertType::OutOfStock->value])->distinct('item_id')->count('item_id'),
                'near_expiry' => StockBatch::expiringWithin(config('beautyflow.expiry_alert_days'))->count(),
            ],
            'order_status' => collect(OrderStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($statusCounts[$s->value] ?? 0)]),
            'sales_last_30_days' => $salesSeries['rows'],
            'top_items' => $this->topItems($monthStart, $today, 5),
            'recent_orders' => Order::latest()->limit(5)->get(['id', 'order_number', 'shipping_name', 'total', 'status', 'created_at']),
            'alerts' => StockAlert::open()->with('item:id,item_name,item_code')->latest()->limit(8)->get(),
        ];
    }

    /** Sales grouped per day or month in [from, to]. */
    public function sales(CarbonImmutable $from, CarbonImmutable $to, string $group = 'day'): array
    {
        $from = $from->startOfDay();
        $to = $to->endOfDay();
        $format = $group === 'month' ? 'Y-m' : 'Y-m-d';

        $orders = Order::query()
            ->whereIn('status', OrderStatus::revenueStatuses())
            ->whereBetween('created_at', [$from, $to])
            ->with('items:id,order_id,quantity,unit_cost,cost_total,line_total')
            ->get(['id', 'total', 'subtotal', 'shipping_fee', 'created_at']);

        $buckets = [];
        $period = $group === 'month'
            ? CarbonPeriod::create($from->startOfMonth(), '1 month', $to)
            : CarbonPeriod::create($from, '1 day', $to);
        foreach ($period as $date) {
            $buckets[$date->format($format)] = ['period' => $date->format($format), 'orders' => 0, 'items_sold' => 0, 'revenue' => 0.0, 'cost' => 0.0, 'gross_profit' => 0.0];
        }

        foreach ($orders as $order) {
            $key = $order->created_at->format($format);
            if (! isset($buckets[$key])) {
                continue;
            }
            $cost = $order->items->sum(fn ($l) => $l->cost_total !== null ? (float) $l->cost_total : (float) $l->unit_cost * $l->quantity);
            $buckets[$key]['orders']++;
            $buckets[$key]['items_sold'] += $order->items->sum('quantity');
            $buckets[$key]['revenue'] += (float) $order->subtotal;
            $buckets[$key]['cost'] += $cost;
        }

        $rows = array_values(array_map(function ($b) {
            $b['revenue'] = round($b['revenue'], 2);
            $b['cost'] = round($b['cost'], 2);
            $b['gross_profit'] = round($b['revenue'] - $b['cost'], 2);

            return $b;
        }, $buckets));

        $totals = [
            'orders' => array_sum(array_column($rows, 'orders')),
            'items_sold' => array_sum(array_column($rows, 'items_sold')),
            'revenue' => round(array_sum(array_column($rows, 'revenue')), 2),
            'cost' => round(array_sum(array_column($rows, 'cost')), 2),
            'gross_profit' => round(array_sum(array_column($rows, 'gross_profit')), 2),
        ];

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'group' => $group, 'rows' => $rows, 'totals' => $totals];
    }

    public function topItems(CarbonImmutable $from, CarbonImmutable $to, int $limit = 10): Collection
    {
        return OrderItem::query()
            ->whereHas('order', fn ($q) => $q->whereIn('status', OrderStatus::revenueStatuses())->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()]))
            ->selectRaw('item_id, item_name, SUM(quantity) as qty_sold, SUM(line_total) as revenue')
            ->groupBy('item_id', 'item_name')
            ->orderByDesc('qty_sold')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => ['item_id' => $r->item_id, 'item_name' => $r->item_name, 'qty_sold' => (int) $r->qty_sold, 'revenue' => round((float) $r->revenue, 2)]);
    }

    /** Current stock position per item. */
    public function stock(): Collection
    {
        $days = config('beautyflow.expiry_alert_days');
        $items = Item::with(['category:id,name', 'brand:id,name'])->orderBy('item_name')->get();
        $sellable = $this->inventory->sellableQuantities($items->pluck('id')->all());

        $batchStats = StockBatch::query()
            ->where('qty_available', '>', 0)
            ->groupBy('item_id')
            ->selectRaw('item_id, SUM(qty_available * unit_cost) as stock_value, MIN(expiry_date) as nearest_expiry')
            ->get()->keyBy('item_id');

        return $items->map(function (Item $item) use ($sellable, $batchStats, $days) {
            $stats = $batchStats->get($item->id);
            $nearest = $stats?->nearest_expiry ? CarbonImmutable::parse($stats->nearest_expiry) : null;
            $status = match (true) {
                $item->stock_qty <= 0 => 'OUT_OF_STOCK',
                $item->stock_qty <= $item->reorder_level => 'LOW_STOCK',
                default => 'IN_STOCK',
            };

            return [
                'id' => $item->id,
                'item_code' => $item->item_code,
                'item_name' => $item->item_name,
                'category' => $item->category?->name,
                'brand' => $item->brand?->name,
                'is_active' => $item->status,
                'stock_qty' => (int) $item->stock_qty,
                'sellable_qty' => (int) ($sellable[$item->id] ?? 0),
                'reserved_qty' => $this->inventory->reservedQuantity($item->id),
                'reorder_level' => (int) $item->reorder_level,
                'stock_status' => $status,
                'nearest_expiry' => $nearest?->toDateString(),
                'expiry_status' => match (true) {
                    ! $nearest => null,
                    $nearest->lte(CarbonImmutable::today()) => 'EXPIRED',
                    $nearest->lte(CarbonImmutable::today()->addDays($days)) => 'NEAR_EXPIRY',
                    default => 'OK',
                },
                'cost_price' => (float) $item->cost_price,
                'list_price' => (float) $item->list_price,
                'stock_value' => round((float) ($stats?->stock_value ?? 0), 2),
            ];
        });
    }

    /** Supplier scorecard: on-time delivery, defect rate and return frequency. */
    public function supplierPerformance(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Collection
    {
        $from ??= CarbonImmutable::today()->subYear();
        $to ??= CarbonImmutable::today();

        $grns = Grn::query()->whereBetween('received_date', [$from->toDateString(), $to->toDateString()])->get()->groupBy('supplier_id');

        return Supplier::orderBy('fname')->get()->map(function (Supplier $s) use ($grns) {
            $list = $grns->get($s->id, collect());
            $withExpected = $list->filter(fn (Grn $g) => $g->expected_date !== null);
            $onTime = $withExpected->filter(fn (Grn $g) => $g->received_date->lte($g->expected_date))->count();
            $received = (int) $list->sum('total_received');
            $rejected = (int) $list->sum('total_rejected');
            $delays = $withExpected->map(fn (Grn $g) => max(0, (int) $g->expected_date->diffInDays($g->received_date, false)));

            $onTimeRate = $withExpected->count() ? round($onTime / $withExpected->count() * 100, 1) : null;
            $defectRate = $received ? round($rejected / $received * 100, 1) : null;
            $returnFrequency = $list->count() ? round($list->where('total_rejected', '>', 0)->count() / $list->count() * 100, 1) : null;

            // Composite 0-100 score: 50% on-time, 30% quality, 20% return frequency.
            $score = $list->count() ? round(
                0.5 * ($onTimeRate ?? 100) + 0.3 * (100 - ($defectRate ?? 0)) + 0.2 * (100 - ($returnFrequency ?? 0)), 1
            ) : null;

            return [
                'supplier_id' => $s->id,
                'sup_code' => $s->sup_code,
                'name' => $s->full_name,
                'is_active' => $s->is_active,
                'lead_time_days' => $s->lead_time_days,
                'grn_count' => $list->count(),
                'on_time_deliveries' => $onTime,
                'on_time_rate' => $onTimeRate,
                'avg_delay_days' => $delays->count() ? round($delays->avg(), 1) : null,
                'units_received' => $received,
                'units_rejected' => $rejected,
                'defect_rate' => $defectRate,
                'return_frequency' => $returnFrequency,
                'purchase_value' => round((float) $list->sum('total_amount'), 2),
                'score' => $score,
            ];
        });
    }

    /** Stream rows as a CSV download (Excel-friendly UTF-8 BOM). */
    public function csv(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : $this->safeCell($v), array_values((array) $row)));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Prevent CSV/formula injection when opened in spreadsheet software. */
    private function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
