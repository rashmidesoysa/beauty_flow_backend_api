<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GrnItem extends Model
{
    protected $fillable = [
        'grn_id', 'item_id', 'batch_number', 'manufacture_date', 'expiry_date',
        'qty_received', 'qty_rejected', 'unit_cost', 'line_total',
    ];

    protected $casts = [
        'grn_id' => 'integer',
        'item_id' => 'integer',
        'manufacture_date' => 'date',
        'expiry_date' => 'date',
        'qty_received' => 'integer',
        'qty_rejected' => 'integer',
        'unit_cost' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    public function grn()
    {
        return $this->belongsTo(Grn::class);
    }

    public function item()
    {
        return $this->belongsTo(Item::class);
    }
}
