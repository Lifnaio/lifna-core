<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountExistsNotification extends Notification
{
    use Queueable;

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('You already have a ' . config()->string('app.name') . ' account')
            ->greeting('Hi,')
            ->line('Someone tried to create an account with this email address, but you already have one.')
            ->action('Sign in', route('login'))
            ->line('Forgotten your password? You can reset it from the sign-in page. If this wasn\'t you, you can ignore this email.');
    }
}
