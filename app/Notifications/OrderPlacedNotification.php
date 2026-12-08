<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to the customer after checkout. */
class OrderPlacedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order->loadMissing('items');
        $currency = config('beautyflow.currency');
        $mail = (new MailMessage)
            ->subject("Order {$order->order_number} received")
            ->greeting("Hi {$order->shipping_name},")
            ->line("Thank you for shopping with Beauty Flow. We received your Cash on Delivery order **{$order->order_number}**.");

        foreach ($order->items as $line) {
            $mail->line("• {$line->item_name} × {$line->quantity} — {$currency} ".number_format((float) $line->line_total, 2));
        }

        return $mail
            ->line("Shipping: {$currency} ".number_format((float) $order->shipping_fee, 2))
            ->line("**Total payable on delivery: {$currency} ".number_format((float) $order->total, 2).'**')
            ->action('Track your order', config('beautyflow.frontend_url').'/account/orders/'.$order->order_number)
            ->line('We will e-mail you as your order progresses.');
    }
}
