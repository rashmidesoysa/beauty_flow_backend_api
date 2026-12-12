<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Concerns\HandlesImageUpload;
use App\Http\Presenters\ItemPresenter;
use App\Http\Requests\ItemCreateRequest;
use App\Http\Requests\ItemUpdateRequest;
use App\Models\Item;
use App\Models\OrderItem;
use App\Services\AlertService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ItemController extends Controller
{
    use HandlesImageUpload;

    private const RELATIONS = ['supplier', 'brand', 'category', 'subCategory', 'createdBy:id,name'];

    public function index()
    {
        $items = Item::with(self::RELATIONS)->orderByDesc('id')->get()->map(fn ($i) => ItemPresenter::admin($i));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function show($id)
    {
        return response()->json(ItemPresenter::admin(Item::with(self::RELATIONS)->findOrFail($id)));
    }

    public function create(ItemCreateRequest $request)
    {
        $item = DB::transaction(fn () => Item::create($this->attributes($request) + [
            'item_code' => $this->generateItemCode(),
            'status' => true,
            'stock_qty' => 0,
            'image_url' => $this->resolveImage($request, 'ItemImages'),
            'created_by' => $request->user()->id,
        ]));

        return response()->json(['success' => true, 'message' => 'Item created successfully', 'data' => ItemPresenter::admin($item->load(self::RELATIONS))], 201);
    }

    public function update(ItemUpdateRequest $request, $id, AlertService $alerts)
    {
        $item = Item::findOrFail($id);
        $item->update($this->attributes($request) + [
            'image_url' => $this->resolveImage($request, 'ItemImages', $item->image_url),
            'updated_by' => $request->user()->id,
        ]);

        // Reorder level may have changed.
        $alerts->checkStockLevels([$item->fresh()]);

        return response()->json(['success' => true, 'message' => 'Item updated successfully', 'data' => ItemPresenter::admin($item->load(self::RELATIONS))]);
    }

    public function updateStatus(Request $request, $id)
    {
        $item = Item::findOrFail($id);
        $item->update(['status' => ! $item->status, 'updated_by' => $request->user()->id]);

        return response()->json([
            'success' => true,
            'message' => $item->status ? 'Item activated successfully' : 'Item deactivated successfully',
            'data' => ['id' => $item->id, 'status' => $item->status, 'is_active' => $item->status],
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $item = Item::findOrFail($id);

        if ($item->stock_qty > 0) {
            throw new BusinessRuleException("{$item->item_name} still has {$item->stock_qty} units in stock. Adjust stock to zero or deactivate the item instead.", 409);
        }
        $openOrders = OrderItem::where('item_id', $item->id)->whereHas('order', fn ($q) => $q->whereIn('status', ['pending', 'confirmed', 'processing', 'shipped']))->exists();
        if ($openOrders) {
            throw new BusinessRuleException("{$item->item_name} is part of open orders and cannot be deleted. Deactivate it instead.", 409);
        }

        DB::transaction(function () use ($item, $request) {
            $item->update(['deleted_by' => $request->user()->id]);
            $item->delete();
        });

        return response()->json(['success' => true, 'message' => 'Item deleted successfully']);
    }

    private function attributes(Request $request): array
    {
        return [
            'item_name' => $request->item_name,
            'description' => $request->description,
            'serial_number' => $request->serial_number,
            'batch_number' => $request->batch_number,
            'barcode' => $request->barcode,
            'supplier_id' => $request->supplier_id ?: null,
            'brand_id' => $request->brand_id ?: null,
            'category_id' => $request->category_id,
            'sub_category_id' => $request->sub_category_id ?: null,
            'cost_price' => $request->cost_price ?? 0,
            'list_price' => $request->list_price ?? 0,
            'avg_price' => $request->avg_price ?? ($request->cost_price ?? 0),
            'unit_pack' => $request->unit_pack,
            'unit_of_measure' => $request->unit_of_measure,
            'group_code' => $request->group_code,
            'type_code' => $request->type_code,
            'price_level' => $request->price_level,
            'reorder_level' => $request->input('reorder_level', config('beautyflow.default_reorder_level')),
            'track_expiry' => $request->has('track_expiry') ? $request->boolean('track_expiry') : true,
        ];
    }

    private function generateItemCode(): string
    {
        $latest = Item::withTrashed()->lockForUpdate()->orderByDesc('id')->value('item_code');
        $next = $latest ? ((int) substr($latest, 4)) + 1 : 1;

        do {
            $code = 'ITEM'.str_pad((string) $next++, 5, '0', STR_PAD_LEFT);
        } while (Item::withTrashed()->where('item_code', $code)->exists());

        return $code;
    }
}
