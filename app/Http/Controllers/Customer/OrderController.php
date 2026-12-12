<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Presenters\OrderPresenter;
use App\Services\OrderService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    public function index(Request $request)
    {
        $page = $request->user()->orders()->withSum('items as items_count', 'quantity')->latest()->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn ($o) => OrderPresenter::summary($o)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $orderNumber)
    {
        $order = $request->user()->orders()->where('order_number', $orderNumber)->firstOrFail();

        return response()->json(['success' => true, 'data' => OrderPresenter::detail($order)]);
    }

    public function store(Request $request)
    {
        $user = $request->user()->load('customer');
        $data = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.item_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1|max:1000',
            'shipping.name' => 'required|string|max:150',
            'shipping.phone' => ['required', 'string', 'regex:/^\+?[0-9 ]{9,15}$/'],
            'shipping.address' => 'required|string|max:255',
            'shipping.city' => 'required|string|max:100',
            'shipping.postal_code' => 'nullable|string|max:20',
            'notes' => 'nullable|string|max:500',
            'payment_method' => 'nullable|in:COD',
        ], ['shipping.phone.regex' => 'Enter a valid phone number.']);

        $order = $this->orders->place($user, $data['items'], $data['shipping'], $data['notes'] ?? null);

        return response()->json(['success' => true, 'message' => 'Order placed successfully', 'data' => OrderPresenter::detail($order)], 201);
    }

    public function cancel(Request $request, string $orderNumber)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:500']);
        $order = $request->user()->orders()->where('order_number', $orderNumber)->firstOrFail();
        $order = $this->orders->cancelByCustomer($order, $request->user(), $data['reason'] ?? null);

        return response()->json(['success' => true, 'message' => 'Order cancelled', 'data' => OrderPresenter::detail($order)]);
    }
}
