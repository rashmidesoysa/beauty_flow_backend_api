<?php

namespace App\Models;

use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Item extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'items';

    /** @use HasFactory<ItemFactory> */
    protected $fillable = [
        'item_code',
        'item_name',
        'description',
        'serial_number',
        'batch_number',
        'barcode',
        'supplier_id',
        'brand_id',
        'category_id',
        'sub_category_id',
        'cost_price',
        'list_price',
        'avg_price',
        'unit_pack',
        'unit_of_measure',
        'group_code',
        'type_code',
        'price_level',
        'status',
        'image_url',
        'stock_qty',
        'reorder_level',
        'track_expiry',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected $casts = [
        'supplier_id' => 'integer',
        'brand_id' => 'integer',
        'category_id' => 'integer',
        'sub_category_id' => 'integer',
        'created_by' => 'integer',
        'status' => 'boolean',
        'track_expiry' => 'boolean',
        'stock_qty' => 'integer',
        'reorder_level' => 'integer',
        'cost_price' => 'decimal:2',
        'list_price' => 'decimal:2',
        'avg_price' => 'decimal:2',
    ];

    public function batches()
    {
        return $this->hasMany(StockBatch::class);
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function approvedReviews()
    {
        return $this->hasMany(Review::class)->where('is_approved', true);
    }

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    /** Batches that can be sold today (in stock and not expired). */
    public function sellableBatches()
    {
        return $this->hasMany(StockBatch::class)->sellable();
    }

    public function isLowStock(): bool
    {
        return $this->stock_qty <= $this->reorder_level;
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function subCategory()
    {
        return $this->belongsTo(SubCategory::class, 'sub_category_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }
}
