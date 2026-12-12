<?php

namespace App\Models;

use App\Enums\StockAlertType;
use Illuminate\Database\Eloquent\Model;

class StockAlert extends Model
{
    protected $fillable = ['type', 'item_id', 'stock_batch_id', 'message', 'resolved_at', 'resolved_by'];

    protected $casts = [
        'item_id' => 'integer',
        'stock_batch_id' => 'integer',
        'type' => StockAlertType::class,
        'resolved_at' => 'datetime',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class);
    }

    public function batch()
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('resolved_at');
    }
}
