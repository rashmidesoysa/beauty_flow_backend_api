<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to the customer every time their order moves to a new status. */
class OrderStatusChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order, public string $fromStatus, public ?string $note = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $status = $this->order->status->label();
        $mail = (new MailMessage)
            ->subject("Order {$this->order->order_number} is now {$status}")
            ->greeting("Hi {$this->order->shipping_name},")
            ->line("Your order **{$this->order->order_number}** status changed from ".ucfirst($this->fromStatus)." to **{$status}**.");

        if ($this->note) {
            $mail->line('Note: '.$this->note);
        }

        return $mail->action('View order', config('beautyflow.frontend_url').'/account/orders/'.$this->order->order_number);
    }
}
