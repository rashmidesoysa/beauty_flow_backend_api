<?php

namespace App\Notifications;

use App\Models\StockAlert;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

class StockAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @var list<array{type:string,message:string,item_id:int}> */
    public array $alerts;

    public function __construct(Collection $alerts)
    {
        $this->afterCommit();
        $this->alerts = $alerts->map(fn (StockAlert $a) => [
            'id' => $a->id,
            'type' => $a->type->value,
            'message' => $a->message,
            'item_id' => $a->item_id,
        ])->values()->all();
    }

    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Beauty Flow stock alert: '.count($this->alerts).' item(s) need attention')
            ->greeting('Stock alert')
            ->line('The automated inventory check raised the following alerts:');

        foreach (array_slice($this->alerts, 0, 25) as $alert) {
            $mail->line('• ['.str_replace('_', ' ', $alert['type']).'] '.$alert['message']);
        }
        if (count($this->alerts) > 25) {
            $mail->line('…and '.(count($this->alerts) - 25).' more.');
        }

        return $mail->action('Open inventory', config('beautyflow.frontend_url').'/admin/inventory');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'stock_alert',
            'title' => count($this->alerts).' stock alert(s)',
            'message' => $this->alerts[0]['message'] ?? '',
            'alerts' => $this->alerts,
            'link' => '/admin/inventory',
        ];
    }
}
