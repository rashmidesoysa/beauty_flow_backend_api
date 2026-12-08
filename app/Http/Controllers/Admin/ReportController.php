<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function dashboard()
    {
        return response()->json(['success' => true, 'data' => $this->reports->dashboard()]);
    }

    public function sales(Request $request)
    {
        [$from, $to, $group] = $this->range($request);

        return response()->json(['success' => true, 'data' => $this->reports->sales($from, $to, $group) + [
            'top_items' => $this->reports->topItems($from, $to, 10),
            'currency' => config('beautyflow.currency'),
        ]]);
    }

    public function salesExport(Request $request)
    {
        [$from, $to, $group] = $this->range($request);
        $report = $this->reports->sales($from, $to, $group);

        return $this->reports->csv("sales-{$group}-{$from->toDateString()}-to-{$to->toDateString()}.csv",
            ['Period', 'Orders', 'Items sold', 'Revenue', 'Cost of goods', 'Gross profit'],
            array_map(fn ($r) => [$r['period'], $r['orders'], $r['items_sold'], $r['revenue'], $r['cost'], $r['gross_profit']], $report['rows']));
    }

    public function stock()
    {
        return response()->json(['success' => true, 'data' => $this->reports->stock()->values()]);
    }

    public function stockExport()
    {
        return $this->reports->csv('stock-report-'.now()->toDateString().'.csv',
            ['Code', 'Item', 'Category', 'Brand', 'Active', 'On hand', 'Sellable', 'Reserved', 'Reorder level', 'Stock status', 'Nearest expiry', 'Expiry status', 'Cost price', 'List price', 'Stock value'],
            $this->reports->stock()->map(fn ($r) => [$r['item_code'], $r['item_name'], $r['category'], $r['brand'], $r['is_active'], $r['stock_qty'], $r['sellable_qty'], $r['reserved_qty'], $r['reorder_level'], $r['stock_status'], $r['nearest_expiry'], $r['expiry_status'], $r['cost_price'], $r['list_price'], $r['stock_value']]));
    }

    public function suppliers(Request $request)
    {
        [$from, $to] = $this->range($request, 365);

        return response()->json(['success' => true, 'data' => $this->reports->supplierPerformance($from, $to)->values(), 'from' => $from->toDateString(), 'to' => $to->toDateString()]);
    }

    public function suppliersExport(Request $request)
    {
        [$from, $to] = $this->range($request, 365);

        return $this->reports->csv('supplier-performance-'.now()->toDateString().'.csv',
            ['Code', 'Supplier', 'GRNs', 'On-time deliveries', 'On-time %', 'Avg delay (days)', 'Units received', 'Units rejected', 'Defect %', 'Return frequency %', 'Purchase value', 'Score'],
            $this->reports->supplierPerformance($from, $to)->map(fn ($r) => [$r['sup_code'], $r['name'], $r['grn_count'], $r['on_time_deliveries'], $r['on_time_rate'], $r['avg_delay_days'], $r['units_received'], $r['units_rejected'], $r['defect_rate'], $r['return_frequency'], $r['purchase_value'], $r['score']]));
    }

    /** @return array{0:CarbonImmutable,1:CarbonImmutable,2:string} */
    private function range(Request $request, int $defaultDays = 30): array
    {
        $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'group' => 'nullable|in:day,month',
        ]);
        $to = $request->filled('to') ? CarbonImmutable::parse($request->to) : CarbonImmutable::today();
        $from = $request->filled('from') ? CarbonImmutable::parse($request->from) : $to->subDays($defaultDays - 1);
        if ($from->diffInDays($to) > 1095) {
            $from = $to->subDays(1095); // cap at 3 years
        }

        return [$from, $to, $request->input('group', 'day')];
    }
}
