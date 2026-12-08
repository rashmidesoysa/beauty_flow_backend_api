<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Presenters\OrderPresenter;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'search' => 'nullable|string|max:100',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $page = Order::with('user:id,email')->withSum('items as items_count', 'quantity')
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->when($request->search, function ($q) use ($request) {
                $term = '%'.$request->search.'%';
                $q->where(fn ($w) => $w->where('order_number', 'like', $term)->orWhere('shipping_name', 'like', $term)->orWhere('shipping_phone', 'like', $term));
            })
            ->when($request->from, fn ($q) => $q->where('created_at', '>=', $request->date('from')->startOfDay()))
            ->when($request->to, fn ($q) => $q->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 20));

        $counts = Order::selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn ($o) => OrderPresenter::summary($o)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'status_counts' => collect(OrderStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($counts[$s->value] ?? 0)]),
        ]);
    }

    public function show($id)
    {
        $order = Order::with(['user:id,email', 'customer'])->findOrFail($id);

        return response()->json(['success' => true, 'data' => OrderPresenter::detail($order, true) + [
            'customer' => $order->customer ? ['id' => $order->customer->id, 'cus_code' => $order->customer->cus_code, 'email' => $order->customer->email, 'phone' => $order->customer->phone] : null,
        ]]);
    }

    public function updateStatus(Request $request, $id, OrderService $orders)
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(OrderStatus::class)],
            'note' => 'nullable|string|max:500|required_if:status,cancelled',
            'restock' => 'nullable|boolean',
        ], ['note.required_if' => 'Please give a reason for cancelling the order.']);

        $order = $orders->transition(Order::findOrFail($id), OrderStatus::from($data['status']), $request->user(), $data['note'] ?? null, $request->boolean('restock', true));

        return response()->json(['success' => true, 'message' => "Order {$order->order_number} is now {$order->status->value}", 'data' => OrderPresenter::detail($order->load('user:id,email'), true)]);
    }
}
