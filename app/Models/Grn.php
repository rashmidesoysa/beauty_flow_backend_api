<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Grn extends Model
{
    use HasFactory;

    protected $fillable = [
        'grn_number', 'supplier_id', 'supplier_invoice_no', 'expected_date', 'received_date',
        'total_amount', 'total_received', 'total_rejected', 'remarks', 'created_by',
    ];

    protected $casts = [
        'supplier_id' => 'integer',
        'created_by' => 'integer',
        'expected_date' => 'date',
        'received_date' => 'date',
        'total_amount' => 'decimal:2',
        'total_received' => 'integer',
        'total_rejected' => 'integer',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items()
    {
        return $this->hasMany(GrnItem::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOnTime(): ?bool
    {
        return $this->expected_date ? $this->received_date->lte($this->expected_date) : null;
    }
}
