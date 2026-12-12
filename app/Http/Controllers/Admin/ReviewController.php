<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Models\Wishlist;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['status' => 'nullable|in:approved,hidden', 'rating' => 'nullable|integer|between:1,5']);

        $page = Review::with(['user:id,name,email', 'item:id,item_code,item_name'])
            ->when($request->status === 'approved', fn ($q) => $q->where('is_approved', true))
            ->when($request->status === 'hidden', fn ($q) => $q->where('is_approved', false))
            ->when($request->rating, fn ($q) => $q->where('rating', $request->rating))
            ->latest()
            ->paginate($request->integer('per_page', 25));

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function toggle($id)
    {
        $review = Review::findOrFail($id);
        $review->update(['is_approved' => ! $review->is_approved]);

        return response()->json(['success' => true, 'message' => $review->is_approved ? 'Review published' : 'Review hidden', 'data' => $review]);
    }

    public function destroy($id)
    {
        Review::findOrFail($id)->delete();

        return response()->json(['success' => true, 'message' => 'Review deleted']);
    }

    /** Most-wished-for products: demand signal for procurement. */
    public function wishlistInsights()
    {
        $rows = Wishlist::query()
            ->selectRaw('item_id, COUNT(*) as wish_count')
            ->groupBy('item_id')
            ->orderByDesc('wish_count')
            ->limit(50)
            ->with('item:id,item_code,item_name,stock_qty,list_price')
            ->get()
            ->map(fn ($w) => [
                'item_id' => $w->item_id,
                'item_code' => $w->item?->item_code,
                'item_name' => $w->item?->item_name,
                'stock_qty' => $w->item?->stock_qty,
                'list_price' => $w->item?->list_price,
                'wish_count' => (int) $w->wish_count,
            ]);

        return response()->json(['success' => true, 'data' => $rows]);
    }
}
