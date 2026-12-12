<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Presenters\ItemPresenter;
use App\Models\Item;
use App\Models\Wishlist;
use App\Services\InventoryService;
use Illuminate\Http\Request;

class WishlistController extends Controller
{
    public function index(Request $request, InventoryService $inventory)
    {
        $entries = Wishlist::where('user_id', $request->user()->id)
            ->whereHas('item', fn ($q) => $q->active())
            ->with(['item.category:id,name', 'item.brand:id,name', 'item.subCategory:id,name'])
            ->latest()
            ->get();
        $stock = $inventory->sellableQuantities($entries->pluck('item_id')->all());

        return response()->json([
            'success' => true,
            'data' => $entries->map(fn ($w) => ItemPresenter::shop($w->item, (int) ($stock[$w->item_id] ?? 0)) + ['added_at' => $w->created_at]),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['item_id' => 'required|integer']);
        $item = Item::active()->findOrFail($data['item_id']);
        Wishlist::firstOrCreate(['user_id' => $request->user()->id, 'item_id' => $item->id]);

        return response()->json(['success' => true, 'message' => "{$item->item_name} added to your wishlist"], 201);
    }

    public function destroy(Request $request, int $itemId)
    {
        Wishlist::where('user_id', $request->user()->id)->where('item_id', $itemId)->delete();

        return response()->json(['success' => true, 'message' => 'Removed from wishlist']);
    }
}
