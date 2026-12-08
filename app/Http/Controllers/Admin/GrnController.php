<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Grn;
use App\Services\GrnService;
use Illuminate\Http\Request;

class GrnController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['supplier_id' => 'nullable|integer', 'from' => 'nullable|date', 'to' => 'nullable|date', 'search' => 'nullable|string|max:100']);

        $page = Grn::with(['supplier:id,sup_code,fname,lname', 'createdBy:id,name'])
            ->withCount('items')
            ->when($request->supplier_id, fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->when($request->from, fn ($q) => $q->where('received_date', '>=', $request->from))
            ->when($request->to, fn ($q) => $q->where('received_date', '<=', $request->to))
            ->when($request->search, fn ($q) => $q->where(fn ($w) => $w->where('grn_number', 'like', '%'.$request->search.'%')->orWhere('supplier_invoice_no', 'like', '%'.$request->search.'%')))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (Grn $g) => $this->present($g)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show($id)
    {
        $grn = Grn::with(['supplier:id,sup_code,fname,lname', 'createdBy:id,name', 'items.item:id,item_code,item_name'])->withCount('items')->findOrFail($id);

        return response()->json(['success' => true, 'data' => $this->present($grn) + [
            'items' => $grn->items->map(fn ($l) => [
                'id' => $l->id,
                'item_id' => $l->item_id,
                'item_code' => $l->item?->item_code,
                'item_name' => $l->item?->item_name,
                'batch_number' => $l->batch_number,
                'manufacture_date' => $l->manufacture_date?->toDateString(),
                'expiry_date' => $l->expiry_date?->toDateString(),
                'qty_received' => $l->qty_received,
                'qty_rejected' => $l->qty_rejected,
                'qty_accepted' => $l->qty_received - $l->qty_rejected,
                'unit_cost' => $l->unit_cost,
                'line_total' => $l->line_total,
            ]),
        ]]);
    }

    public function store(Request $request, GrnService $service)
    {
        $data = $request->validate([
            'supplier_id' => 'required|integer|exists:supplier,id,deleted_at,NULL',
            'supplier_invoice_no' => 'nullable|string|max:100',
            'expected_date' => 'nullable|date',
            'received_date' => 'required|date|before_or_equal:today',
            'remarks' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:100',
            'items.*.item_id' => 'required|integer|distinct|exists:items,id,deleted_at,NULL',
            'items.*.batch_number' => 'required|string|max:100',
            'items.*.manufacture_date' => 'nullable|date|before_or_equal:today',
            'items.*.expiry_date' => 'nullable|date|after:items.*.manufacture_date|after:today',
            'items.*.qty_received' => 'required|integer|min:1|max:1000000',
            'items.*.qty_rejected' => 'nullable|integer|min:0|lte:items.*.qty_received',
            'items.*.unit_cost' => 'required|numeric|min:0|max:100000000',
        ], [
            'items.*.expiry_date.after' => 'Expiry date must be in the future (and after the manufacture date).',
            'items.*.qty_rejected.lte' => 'Rejected quantity cannot exceed received quantity.',
            'items.*.item_id.distinct' => 'Each item can appear only once per GRN. Use separate GRNs for multiple batches of the same item.',
        ]);

        $grn = $service->create($data, $request->user()->id);

        return response()->json(['success' => true, 'message' => "GRN {$grn->grn_number} posted and stock updated", 'data' => $this->present($grn->loadCount('items'))], 201);
    }

    private function present(Grn $g): array
    {
        return [
            'id' => $g->id,
            'grn_number' => $g->grn_number,
            'supplier' => $g->supplier ? ['id' => $g->supplier->id, 'sup_code' => $g->supplier->sup_code, 'name' => $g->supplier->full_name] : null,
            'supplier_invoice_no' => $g->supplier_invoice_no,
            'expected_date' => $g->expected_date?->toDateString(),
            'received_date' => $g->received_date?->toDateString(),
            'on_time' => $g->isOnTime(),
            'total_amount' => $g->total_amount,
            'total_received' => $g->total_received,
            'total_rejected' => $g->total_rejected,
            'items_count' => $g->items_count ?? null,
            'remarks' => $g->remarks,
            'created_by_name' => $g->relationLoaded('createdBy') ? $g->createdBy?->name : null,
            'created_at' => $g->created_at,
        ];
    }
}
