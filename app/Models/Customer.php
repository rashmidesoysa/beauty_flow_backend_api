<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = '_tblm__customer';

    protected $fillable = [
        'user_id',
        'cus_code',
        'fname',
        'lname',
        'email',
        'phone',
        'address',
        'city',
        'postal_code',
        'is_active',
        'remarks',
        'deleted_by',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'customer_id');
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->fname.' '.$this->lname);
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }
}
