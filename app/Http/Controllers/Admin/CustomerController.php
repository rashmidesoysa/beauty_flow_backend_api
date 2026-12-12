<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Presenters\OrderPresenter;
use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);

        $page = Customer::query()
            ->withCount('orders')
            ->withSum(['orders as total_spent' => fn ($q) => $q->whereIn('status', OrderStatus::revenueStatuses())], 'total')
            ->when($request->search, function ($q) use ($request) {
                $term = '%'.$request->search.'%';
                $q->where(fn ($w) => $w->where('fname', 'like', $term)->orWhere('lname', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term)->orWhere('cus_code', 'like', $term));
            })
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (Customer $c) => [
                'id' => $c->id,
                'cus_code' => $c->cus_code,
                'name' => $c->full_name,
                'email' => $c->email,
                'phone' => $c->phone,
                'city' => $c->city,
                'is_active' => $c->is_active,
                'orders_count' => $c->orders_count,
                'total_spent' => round((float) $c->total_spent, 2),
                'created_at' => $c->created_at,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show($id)
    {
        $customer = Customer::with(['orders' => fn ($q) => $q->withSum('items as items_count', 'quantity')->latest()->limit(50)])->findOrFail($id);

        return response()->json(['success' => true, 'data' => [
            'id' => $customer->id,
            'cus_code' => $customer->cus_code,
            'fname' => $customer->fname,
            'lname' => $customer->lname,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'address' => $customer->address,
            'city' => $customer->city,
            'postal_code' => $customer->postal_code,
            'is_active' => $customer->is_active,
            'created_at' => $customer->created_at,
            'orders' => $customer->orders->map(fn ($o) => OrderPresenter::summary($o)),
        ]]);
    }

    public function toggleStatus(Request $request, $id)
    {
        $customer = Customer::with('user')->findOrFail($id);
        $customer->update(['is_active' => ! $customer->is_active]);

        if (! $customer->is_active) {
            $customer->user?->tokens()->delete(); // force sign-out everywhere
        }

        return response()->json(['success' => true, 'message' => $customer->is_active ? 'Customer activated' : 'Customer deactivated', 'data' => ['id' => $customer->id, 'is_active' => $customer->is_active]]);
    }
}
