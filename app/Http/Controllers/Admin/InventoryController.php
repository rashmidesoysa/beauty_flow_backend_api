<?php

namespace App\Http\Controllers\Admin;

use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\StockAlert;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Services\AlertService;
use App\Services\InventoryService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(private readonly InventoryService $inventory, private readonly AlertService $alerts) {}

    /** Stock position for every item, filterable by status. */
    public function index(Request $request, ReportService $reports)
    {
        $request->validate([
            'status' => 'nullable|in:IN_STOCK,LOW_STOCK,OUT_OF_STOCK,NEAR_EXPIRY,EXPIRED',
            'search' => 'nullable|string|max:100',
        ]);

        $rows = $reports->stock()
            ->when($request->filled('status'), fn ($c) => $c->filter(fn ($r) => $r['stock_status'] === $request->status || $r['expiry_status'] === $request->status))
            ->when($request->filled('search'), fn ($c) => $c->filter(fn ($r) => str_contains(strtolower($r['item_name'].' '.$r['item_code']), strtolower($request->search))))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $rows,
            'summary' => [
                'items' => $rows->count(),
                'low_stock' => $rows->where('stock_status', 'LOW_STOCK')->count(),
                'out_of_stock' => $rows->where('stock_status', 'OUT_OF_STOCK')->count(),
                'near_expiry' => $rows->where('expiry_status', 'NEAR_EXPIRY')->count(),
                'stock_value' => round($rows->sum('stock_value'), 2),
            ],
        ]);
    }

    public function batches($itemId)
    {
        $item = Item::withTrashed()->findOrFail($itemId);
        $batches = StockBatch::where('item_id', $item->id)->fefo()->get()->map(fn (StockBatch $b) => [
            'id' => $b->id,
            'batch_number' => $b->batch_number,
            'manufacture_date' => $b->manufacture_date?->toDateString(),
            'expiry_date' => $b->expiry_date?->toDateString(),
            'days_to_expiry' => $b->daysToExpiry(),
            'qty_received' => $b->qty_received,
            'qty_available' => $b->qty_available,
            'unit_cost' => $b->unit_cost,
            'received_at' => $b->received_at,
            'is_expired' => $b->expiry_date !== null && $b->expiry_date->lte(today()),
        ]);

        return response()->json(['success' => true, 'item' => ['id' => $item->id, 'item_code' => $item->item_code, 'item_name' => $item->item_name, 'stock_qty' => $item->stock_qty, 'reorder_level' => $item->reorder_level], 'data' => $batches]);
    }

    public function movements(Request $request)
    {
        $request->validate([
            'item_id' => 'nullable|integer',
            'type' => ['nullable', Rule::enum(StockMovementType::class)],
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $page = StockMovement::with(['item:id,item_code,item_name', 'batch:id,batch_number', 'createdBy:id,name'])
            ->when($request->item_id, fn ($q) => $q->where('item_id', $request->item_id))
            ->when($request->type, fn ($q) => $q->where('type', $request->type))
            ->when($request->from, fn ($q) => $q->where('created_at', '>=', $request->date('from')->startOfDay()))
            ->when($request->to, fn ($q) => $q->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 50));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (StockMovement $m) => [
                'id' => $m->id,
                'created_at' => $m->created_at,
                'type' => $m->type->value,
                'quantity' => $m->quantity,
                'balance_after' => $m->balance_after,
                'item' => $m->item ? ['id' => $m->item->id, 'item_code' => $m->item->item_code, 'item_name' => $m->item->item_name] : null,
                'batch_number' => $m->batch?->batch_number,
                'note' => $m->note,
                'by' => $m->createdBy?->name,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function adjust(Request $request)
    {
        $data = $request->validate([
            'item_id' => 'required|integer|exists:items,id',
            'quantity' => 'required|integer|not_in:0|between:-100000,100000',
            'reason' => 'required|string|min:3|max:255',
            'stock_batch_id' => 'nullable|integer|exists:stock_batches,id',
            'batch_number' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|date|after:today',
        ]);

        $item = Item::findOrFail($data['item_id']);
        if ($data['quantity'] > 0 && empty($data['stock_batch_id']) && $item->track_expiry && empty($data['expiry_date'])) {
            return response()->json(['success' => false, 'message' => 'Validation Error', 'errors' => ['expiry_date' => ['Expiry date is required when adding a new batch for this item.']]], 422);
        }

        $this->inventory->adjust($item, (int) $data['quantity'], $data['reason'], $request->user()->id, $data['stock_batch_id'] ?? null, array_filter([
            'batch_number' => $data['batch_number'] ?? null,
            'expiry_date' => $data['expiry_date'] ?? null,
        ]));

        $item->refresh();
        $this->alerts->checkStockLevels([$item]);

        return response()->json(['success' => true, 'message' => 'Stock adjusted', 'data' => ['item_id' => $item->id, 'stock_qty' => $item->stock_qty]]);
    }

    public function alerts(Request $request)
    {
        $request->validate(['status' => 'nullable|in:open,resolved,all', 'type' => 'nullable|string']);
        $status = $request->input('status', 'open');

        $alerts = StockAlert::with(['item:id,item_code,item_name,stock_qty,reorder_level', 'batch:id,batch_number,expiry_date,qty_available'])
            ->when($status === 'open', fn ($q) => $q->whereNull('resolved_at'))
            ->when($status === 'resolved', fn ($q) => $q->whereNotNull('resolved_at'))
            ->when($request->type, fn ($q) => $q->where('type', $request->type))
            ->latest()
            ->limit(500)
            ->get();

        return response()->json(['success' => true, 'data' => $alerts]);
    }

    public function resolveAlert(Request $request, $id)
    {
        $alert = StockAlert::findOrFail($id);
        $alert->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id]);

        return response()->json(['success' => true, 'message' => 'Alert resolved']);
    }

    /** Run the automated checks on demand (same as the daily schedule). */
    public function runChecks(Request $request)
    {
        $expired = $this->inventory->writeOffExpired($request->user()->id);
        $this->alerts->recordExpired($expired);
        $result = $this->alerts->scanAll();

        return response()->json(['success' => true, 'message' => 'Inventory checks completed', 'data' => $result + ['expired_batches_written_off' => $expired->count()]]);
    }

    public function reconcile(Request $request)
    {
        $fix = $request->boolean('fix');
        $discrepancies = $this->inventory->reconcile($fix, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => $discrepancies ? ($fix ? 'Discrepancies corrected' : 'Discrepancies found') : 'Stock is fully reconciled',
            'data' => ['fixed' => $fix, 'discrepancies' => $discrepancies],
        ]);
    }
}
