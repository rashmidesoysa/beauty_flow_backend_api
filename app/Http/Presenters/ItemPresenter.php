<?php

namespace App\Http\Presenters;

use App\Models\Item;

/** Consistent JSON shapes for items (admin view exposes cost data, shop view never does). */
class ItemPresenter
{
    public static function admin(Item $item): array
    {
        return [
            'id' => $item->id,
            'item_code' => $item->item_code,
            'item_name' => $item->item_name,
            'description' => $item->description,
            'serial_number' => $item->serial_number,
            'batch_number' => $item->batch_number,
            'barcode' => $item->barcode,
            'supplier_id' => $item->supplier_id,
            'supplier_name' => $item->relationLoaded('supplier') && $item->supplier ? $item->supplier->full_name : null,
            'brand_id' => $item->brand_id,
            'brand_name' => $item->relationLoaded('brand') ? $item->brand?->name : null,
            'category_id' => $item->category_id,
            'category_name' => $item->relationLoaded('category') ? $item->category?->name : null,
            'sub_category_id' => $item->sub_category_id,
            'sub_category_name' => $item->relationLoaded('subCategory') ? $item->subCategory?->name : null,
            'cost_price' => $item->cost_price,
            'list_price' => $item->list_price,
            'avg_price' => $item->avg_price,
            'unit_pack' => $item->unit_pack,
            'unit_of_measure' => $item->unit_of_measure,
            'group_code' => $item->group_code,
            'type_code' => $item->type_code,
            'price_level' => $item->price_level,
            'stock_qty' => (int) $item->stock_qty,
            'reorder_level' => (int) $item->reorder_level,
            'track_expiry' => (bool) $item->track_expiry,
            'status' => $item->status,
            'is_active' => $item->status,
            'image_url' => $item->image_url,
            'created_by' => $item->created_by,
            'created_by_name' => $item->relationLoaded('createdBy') ? $item->createdBy?->name : null,
            'created_at' => $item->created_at,
            'updated_at' => $item->updated_at,
        ];
    }

    public static function shop(Item $item, int $available, ?float $rating = null, int $reviewCount = 0): array
    {
        return [
            'id' => $item->id,
            'item_code' => $item->item_code,
            'item_name' => $item->item_name,
            'description' => $item->description,
            'brand_id' => $item->brand_id,
            'brand_name' => $item->relationLoaded('brand') ? $item->brand?->name : null,
            'category_id' => $item->category_id,
            'category_name' => $item->relationLoaded('category') ? $item->category?->name : null,
            'sub_category_id' => $item->sub_category_id,
            'sub_category_name' => $item->relationLoaded('subCategory') ? $item->subCategory?->name : null,
            'list_price' => $item->list_price,
            'unit_pack' => $item->unit_pack,
            'unit_of_measure' => $item->unit_of_measure,
            'image_url' => $item->image_url,
            'available_qty' => $available,
            'in_stock' => $available > 0,
            'rating' => $rating !== null ? round($rating, 1) : null,
            'review_count' => $reviewCount,
            'created_at' => $item->created_at,
        ];
    }
}
