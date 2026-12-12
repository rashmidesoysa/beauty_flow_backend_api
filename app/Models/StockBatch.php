<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockBatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'item_id', 'grn_item_id', 'batch_number', 'manufacture_date', 'expiry_date',
        'qty_received', 'qty_available', 'unit_cost', 'received_at',
    ];

    protected $casts = [
        'item_id' => 'integer',
        'grn_item_id' => 'integer',
        'manufacture_date' => 'date',
        'expiry_date' => 'date',
        'received_at' => 'datetime',
        'qty_received' => 'integer',
        'qty_available' => 'integer',
        'unit_cost' => 'decimal:2',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class);
    }

    public function grnItem()
    {
        return $this->belongsTo(GrnItem::class);
    }

    /** In stock and not yet expired (a batch expiring today is no longer sellable). */
    public function scopeSellable(Builder $query): Builder
    {
        return $query->where('qty_available', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>', now()->toDateString()));
    }

    /** First-Expiry-First-Out ordering; batches without expiry go last, then oldest received first. */
    public function scopeFefo(Builder $query): Builder
    {
        return $query->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')
            ->orderBy('id');
    }

    public function scopeExpiringWithin(Builder $query, int $days): Builder
    {
        return $query->where('qty_available', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '>', now()->toDateString())
            ->where('expiry_date', '<=', now()->addDays($days)->toDateString());
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('qty_available', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', now()->toDateString());
    }

    public function daysToExpiry(): ?int
    {
        return $this->expiry_date ? (int) now()->startOfDay()->diffInDays($this->expiry_date, false) : null;
    }
}
