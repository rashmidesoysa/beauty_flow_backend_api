<?php

namespace App\Models;

use App\Enums\StockMovementType;
use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    protected $fillable = [
        'item_id', 'stock_batch_id', 'type', 'quantity', 'balance_after',
        'reference_type', 'reference_id', 'note', 'created_by',
    ];

    protected $casts = [
        'item_id' => 'integer',
        'stock_batch_id' => 'integer',
        'reference_id' => 'integer',
        'created_by' => 'integer',
        'type' => StockMovementType::class,
        'quantity' => 'integer',
        'balance_after' => 'integer',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class);
    }

    public function batch()
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }

    public function reference()
    {
        return $this->morphTo();
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
