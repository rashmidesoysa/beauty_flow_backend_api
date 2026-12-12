<?php

namespace App\Models;

use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use HasFactory, SoftDeletes;

    /** @use HasFactory<SupplierFactory> */
    protected $table = 'supplier';

    protected $fillable = [
        'sup_code',
        'fname',
        'lname',
        'email',
        'phone',
        'address',
        'city',
        'Taxcode',
        'currentBalance',
        'remarks',
        'is_active',
        'lead_time_days',
        'payment_terms',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'currentBalance' => 'decimal:2',
        'lead_time_days' => 'integer',
    ];

    public function grns()
    {
        return $this->hasMany(Grn::class);
    }

    public function items()
    {
        return $this->hasMany(Item::class);
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->fname.' '.$this->lname);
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
