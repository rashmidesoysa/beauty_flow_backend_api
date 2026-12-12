<?php

namespace App\Http\Controllers\Customer;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Order;
use App\Models\Review;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /** Only customers who received the product can review it (verified purchase). */
    public function store(Request $request, int $itemId)
    {
        $data = $request->validate([
            'rating' => 'required|integer|between:1,5',
            'title' => 'nullable|string|max:150',
            'comment' => 'nullable|string|max:2000',
        ]);
        $item = Item::active()->findOrFail($itemId);
        $user = $request->user();

        $order = Order::where('user_id', $user->id)
            ->where('status', OrderStatus::Delivered->value)
            ->whereHas('items', fn ($q) => $q->where('item_id', $item->id))
            ->latest()
            ->first();

        if (! $order) {
            throw new BusinessRuleException('You can review a product after it has been delivered to you.', 403);
        }

        $review = Review::updateOrCreate(
            ['user_id' => $user->id, 'item_id' => $item->id],
            $data + ['order_id' => $order->id, 'is_approved' => true]
        );

        return response()->json(['success' => true, 'message' => 'Thank you for your review!', 'data' => $review], $review->wasRecentlyCreated ? 201 : 200);
    }

    /** Lets the product page know whether to show the review form. */
    public function eligibility(Request $request, int $itemId)
    {
        $user = $request->user();
        $eligible = Order::where('user_id', $user->id)->where('status', OrderStatus::Delivered->value)
            ->whereHas('items', fn ($q) => $q->where('item_id', $itemId))->exists();

        return response()->json(['success' => true, 'data' => [
            'eligible' => $eligible,
            'existing' => Review::where('user_id', $user->id)->where('item_id', $itemId)->first(),
        ]]);
    }
}
