<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number', 'user_id', 'customer_id', 'status', 'payment_method', 'payment_status',
        'subtotal', 'shipping_fee', 'total', 'shipping_name', 'shipping_phone', 'shipping_address',
        'shipping_city', 'shipping_postal_code', 'notes', 'confirmed_at', 'shipped_at',
        'delivered_at', 'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'customer_id' => 'integer',
        'status' => OrderStatus::class,
        'subtotal' => 'decimal:2',
        'shipping_fee' => 'decimal:2',
        'total' => 'decimal:2',
        'confirmed_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function histories()
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }
}
