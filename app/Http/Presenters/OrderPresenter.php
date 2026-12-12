<?php

namespace App\Http\Presenters;

use App\Models\Order;

class OrderPresenter
{
    public static function summary(Order $o): array
    {
        return [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'status' => $o->status->value,
            'payment_method' => $o->payment_method,
            'payment_status' => $o->payment_status,
            'subtotal' => $o->subtotal,
            'shipping_fee' => $o->shipping_fee,
            'total' => $o->total,
            'items_count' => $o->items_count ?? ($o->relationLoaded('items') ? $o->items->sum('quantity') : null),
            'customer_name' => $o->shipping_name,
            'customer_email' => $o->relationLoaded('user') ? $o->user?->email : null,
            'shipping_city' => $o->shipping_city,
            'created_at' => $o->created_at,
        ];
    }

    public static function detail(Order $o, bool $admin = false): array
    {
        $o->loadMissing(['items.item:id,image_url', 'histories.changedBy:id,name,user_type', 'payment']);

        return self::summary($o) + [
            'shipping' => [
                'name' => $o->shipping_name,
                'phone' => $o->shipping_phone,
                'address' => $o->shipping_address,
                'city' => $o->shipping_city,
                'postal_code' => $o->shipping_postal_code,
            ],
            'notes' => $o->notes,
            'confirmed_at' => $o->confirmed_at,
            'shipped_at' => $o->shipped_at,
            'delivered_at' => $o->delivered_at,
            'cancelled_at' => $o->cancelled_at,
            'cancel_reason' => $o->cancel_reason,
            'can_cancel' => $o->status->customerCancellable(),
            'allowed_transitions' => $admin ? array_map(fn ($s) => $s->value, $o->status->allowedTransitions()) : [],
            'items' => $o->items->map(fn ($l) => array_diff_key([
                'id' => $l->id,
                'item_id' => $l->item_id,
                'item_code' => $l->item_code,
                'item_name' => $l->item_name,
                'image_url' => $l->item?->image_url,
                'unit_price' => $l->unit_price,
                'quantity' => $l->quantity,
                'line_total' => $l->line_total,
                'unit_cost' => $l->unit_cost,
            ], $admin ? [] : ['unit_cost' => true])),
            'history' => $o->histories->map(fn ($h) => [
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'note' => $h->note,
                'changed_by' => $admin ? $h->changedBy?->name : ($h->changedBy?->user_type === 'A' ? 'Beauty Flow' : 'You'),
                'created_at' => $h->created_at,
            ]),
            'payment' => $o->payment ? [
                'method' => $o->payment->method,
                'status' => $o->payment->status,
                'amount' => $o->payment->amount,
                'paid_at' => $o->payment->paid_at,
            ] : null,
        ];
    }
}
