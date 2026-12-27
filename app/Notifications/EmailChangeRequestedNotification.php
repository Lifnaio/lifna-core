<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailChangeRequestedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $newEmail) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your account email address is being changed')
            ->greeting('Hi,')
            ->line("Someone signed in to your account asked to change its email address to {$this->newEmail}. It changes once they confirm the new address.")
            ->line('If this was you, there is nothing to do here.')
            ->action('Reset your password', route('password.request'))
            ->line('If this wasn\'t you, reset your password now. That cancels the change and signs out every other device.');
    }
}
