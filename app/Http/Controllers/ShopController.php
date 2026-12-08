<?php

namespace App\Http\Controllers;

use App\Http\Presenters\ItemPresenter;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Item;
use App\Models\Review;
use App\Services\InventoryService;
use App\Services\OrderService;
use Illuminate\Http\Request;

/** Public, read-only catalogue API for the customer portal. Never exposes cost or supplier data. */
class ShopController extends Controller
{
    public function __construct(private readonly InventoryService $inventory) {}

    public function getItems(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'category' => 'nullable',
            'sub_category' => 'nullable|integer',
            'brand' => 'nullable',
            'min_price' => 'nullable|numeric|min:0',
            'max_price' => 'nullable|numeric|min:0',
            'in_stock' => 'nullable|boolean',
            'sort' => 'nullable|in:newest,oldest,price_low,price_high,name,rating',
            'per_page' => 'nullable|integer|min:1|max:60',
            'page' => 'nullable|integer|min:1',
        ]);

        $query = Item::query()
            ->active()
            ->with(['category:id,name', 'brand:id,name', 'subCategory:id,name'])
            ->withAvg('approvedReviews as rating', 'rating')
            ->withCount('approvedReviews as review_count');

        if (! empty($filters['search'])) {
            $term = '%'.str_replace(['%', '_'], ['[%]', '[_]'], $filters['search']).'%';
            $query->where(fn ($q) => $q->where('item_name', 'like', $term)->orWhere('description', 'like', $term));
        }
        if (! empty($filters['category']) && $filters['category'] !== 'all') {
            $query->where('category_id', (int) $filters['category']);
        }
        if (! empty($filters['sub_category'])) {
            $query->where('sub_category_id', (int) $filters['sub_category']);
        }
        if (! empty($filters['brand'])) {
            $brands = array_filter(array_map('intval', explode(',', (string) $filters['brand'])));
            $query->whereIn('brand_id', $brands);
        }
        if (isset($filters['min_price'])) {
            $query->where('list_price', '>=', $filters['min_price']);
        }
        if (isset($filters['max_price'])) {
            $query->where('list_price', '<=', $filters['max_price']);
        }
        if ($request->boolean('in_stock')) {
            $query->whereHas('batches', fn ($q) => $q->sellable());
        }

        match ($filters['sort'] ?? 'newest') {
            'price_low' => $query->orderBy('list_price'),
            'price_high' => $query->orderByDesc('list_price'),
            'oldest' => $query->orderBy('created_at'),
            'name' => $query->orderBy('item_name'),
            'rating' => $query->orderByDesc('rating'),
            default => $query->orderByDesc('created_at'),
        };
        $query->orderByDesc('id');

        $page = $query->paginate($filters['per_page'] ?? 12);
        $stock = $this->inventory->sellableQuantities($page->getCollection()->pluck('id')->all());

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (Item $i) => ItemPresenter::shop($i, (int) ($stock[$i->id] ?? 0), $i->rating !== null ? (float) $i->rating : null, (int) $i->review_count))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function getCategories()
    {
        $categories = Category::withCount(['items' => fn ($q) => $q->active()])->orderBy('name')->get(['id', 'name', 'description', 'image_url']);

        return response()->json(['success' => true, 'data' => $categories]);
    }

    public function getBrands()
    {
        $brands = Brand::withCount(['items' => fn ($q) => $q->active()])->orderBy('name')->get(['id', 'name', 'image_url', 'category_id']);

        return response()->json(['success' => true, 'data' => $brands]);
    }

    public function getItemDetails($id)
    {
        $item = Item::active()
            ->with(['category:id,name', 'brand:id,name', 'subCategory:id,name'])
            ->withAvg('approvedReviews as rating', 'rating')
            ->withCount('approvedReviews as review_count')
            ->findOrFail($id);

        $available = $this->inventory->availableToPromise($item->id);
        $nearest = $item->sellableBatches()->whereNotNull('expiry_date')->min('expiry_date');

        return response()->json(ItemPresenter::shop($item, $available, $item->rating !== null ? (float) $item->rating : null, (int) $item->review_count) + [
            'best_before' => $nearest ? substr((string) $nearest, 0, 10) : null,
        ]);
    }

    public function getItemReviews($id)
    {
        Item::active()->findOrFail($id);
        $reviews = Review::with('user:id,name')->where('item_id', $id)->where('is_approved', true)->latest()->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $reviews->getCollection()->map(fn ($r) => [
                'id' => $r->id,
                'rating' => $r->rating,
                'title' => $r->title,
                'comment' => $r->comment,
                'author' => $r->user ? explode(' ', $r->user->name)[0] : 'Customer',
                'created_at' => $r->created_at,
            ]),
            'meta' => ['current_page' => $reviews->currentPage(), 'last_page' => $reviews->lastPage(), 'total' => $reviews->total()],
        ]);
    }

    /** Re-price and stock-check a client-side cart. */
    public function validateCart(Request $request, OrderService $orders)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.item_id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1|max:1000',
        ]);
        $quote = $orders->quote($data['items']);

        return response()->json([
            'success' => true,
            'data' => [
                'lines' => array_map(fn ($l) => collect($l)->except('item')->all(), $quote['lines']),
                'problems' => $quote['problems'],
                'subtotal' => $quote['subtotal'],
                'shipping_fee' => $quote['shipping_fee'],
                'total' => $quote['total'],
                'currency' => config('beautyflow.currency'),
                'free_shipping_threshold' => config('beautyflow.free_shipping_threshold'),
            ],
        ]);
    }
}
