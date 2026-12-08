<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Requests\SupplierCreateRequest;
use App\Http\Requests\SupplierStatusUpdateRequest;
use App\Http\Requests\SupplierUpdateRequest;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        $suppliers = Supplier::with('createdBy:id,name')
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->search.'%';
                $q->where(fn ($w) => $w->where('fname', 'like', $term)->orWhere('lname', 'like', $term)
                    ->orWhere('email', 'like', $term)->orWhere('sup_code', 'like', $term)->orWhere('city', 'like', $term));
            })
            ->orderBy('fname')
            ->get()
            ->map(fn ($s) => $this->present($s));

        return response()->json(['success' => true, 'message' => 'Suppliers retrieved successfully', 'suppliers' => $suppliers]);
    }

    public function create(SupplierCreateRequest $request)
    {
        $supplier = DB::transaction(fn () => Supplier::create($this->attributes($request) + [
            'sup_code' => $this->generateSupplierCode(),
            'currentBalance' => $request->input('currentBalance', 0),
            'created_by' => $request->user()->id,
        ]));

        return response()->json(['success' => true, 'message' => 'Supplier created successfully', 'supplier' => $this->present($supplier)], 201);
    }

    public function show($id)
    {
        $supplier = Supplier::with('createdBy:id,name')->findOrFail($id);

        return response()->json($this->present($supplier) + ['status' => $supplier->is_active ? 'active' : 'inactive']);
    }

    public function update(SupplierUpdateRequest $request, $id)
    {
        $supplier = Supplier::findOrFail($id);
        $supplier->update($this->attributes($request) + [
            'currentBalance' => $request->input('currentBalance', $supplier->currentBalance),
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Supplier updated successfully', 'supplier' => $this->present($supplier->load('createdBy:id,name'))]);
    }

    public function updateSupplierStatus(SupplierStatusUpdateRequest $request, $id)
    {
        $supplier = Supplier::findOrFail($id);
        $supplier->update(['is_active' => $request->status === 'active', 'updated_by' => $request->user()->id]);

        return response()->json([
            'success' => true,
            'message' => 'Supplier status updated successfully',
            'supplier' => ['id' => $supplier->id, 'is_active' => $supplier->is_active, 'fname' => $supplier->fname, 'lname' => $supplier->lname],
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $supplier = Supplier::withCount('grns')->findOrFail($id);
        if ($supplier->grns_count > 0) {
            throw new BusinessRuleException('This supplier has goods received notes on record. Deactivate the supplier instead of deleting it.', 409);
        }

        DB::transaction(function () use ($supplier, $request) {
            $supplier->update(['deleted_by' => $request->user()->id]);
            $supplier->delete();
        });

        return response()->json(['success' => true, 'message' => 'Supplier deleted successfully']);
    }

    private function attributes(Request $request): array
    {
        return [
            'fname' => $request->fname,
            'lname' => $request->lname,
            'email' => strtolower($request->email),
            'phone' => $request->phone,
            'address' => $request->address,
            'city' => $request->city,
            'Taxcode' => $request->Taxcode,
            'remarks' => $request->remarks,
            'lead_time_days' => $request->input('lead_time_days', 7),
            'payment_terms' => $request->payment_terms,
        ];
    }

    private function present(Supplier $s): array
    {
        return [
            'id' => $s->id,
            'sup_code' => $s->sup_code,
            'fname' => $s->fname,
            'lname' => $s->lname,
            'email' => $s->email,
            'phone' => $s->phone,
            'address' => $s->address,
            'city' => $s->city,
            'Taxcode' => $s->Taxcode,
            'currentBalance' => $s->currentBalance,
            'remarks' => $s->remarks,
            'lead_time_days' => $s->lead_time_days,
            'payment_terms' => $s->payment_terms,
            'is_active' => (bool) ($s->is_active ?? true),
            'created_by' => $s->created_by,
            'created_by_name' => $s->relationLoaded('createdBy') ? $s->createdBy?->name : null,
            'created_at' => $s->created_at,
            'updated_at' => $s->updated_at,
        ];
    }

    private function generateSupplierCode(): string
    {
        $latest = Supplier::withTrashed()->lockForUpdate()->orderByDesc('id')->value('sup_code');
        $next = $latest ? ((int) substr($latest, 3)) + 1 : 1;

        do {
            $code = 'SUP'.str_pad((string) $next++, 5, '0', STR_PAD_LEFT);
        } while (Supplier::withTrashed()->where('sup_code', $code)->exists());

        return $code;
    }
}
