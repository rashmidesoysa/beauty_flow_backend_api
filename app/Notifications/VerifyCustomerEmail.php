<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/** Account verification e-mail with a signed, expiring link. */
class VerifyCustomerEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function verificationUrl(object $notifiable): string
    {
        return URL::temporarySignedRoute('customer.verification.verify', now()->addHours(48), [
            'id' => $notifiable->getKey(),
            'hash' => sha1($notifiable->getEmailForVerification()),
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Verify your Beauty Flow account')
            ->greeting("Welcome, {$notifiable->name}!")
            ->line('Please confirm your e-mail address to secure your account.')
            ->action('Verify e-mail address', $this->verificationUrl($notifiable))
            ->line('This link expires in 48 hours. If you did not create an account, you can ignore this e-mail.');
    }
}
