<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Review extends Model
{
    protected $fillable = ['user_id', 'item_id', 'order_id', 'rating', 'title', 'comment', 'is_approved'];

    protected $casts = [
        'user_id' => 'integer',
        'item_id' => 'integer',
        'order_id' => 'integer',
        'rating' => 'integer',
        'is_approved' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function item()
    {
        return $this->belongsTo(Item::class);
    }
}
