<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** In-app notification for admins when a customer places an order. */
class NewOrderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'new_order',
            'title' => 'New order '.$this->order->order_number,
            'message' => $this->order->shipping_name.' placed an order of '.config('beautyflow.currency').' '.number_format((float) $this->order->total, 2),
            'order_id' => $this->order->id,
            'link' => '/admin/orders/'.$this->order->id,
        ];
    }
}
