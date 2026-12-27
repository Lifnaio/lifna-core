<?php

namespace App\Notifications;

use App\Services\EmailChangeService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailChangeLinkNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $url) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirm your new email address')
            ->greeting('Hi,')
            ->line('Confirm this address to use it for your ' . config()->string('app.name') . ' account. You need to be signed in to that account.')
            ->action('Confirm email address', $this->url)
            ->line('This link works for ' . EmailChangeService::LINK_EXPIRES_IN_MINUTES . ' minutes. If you didn\'t ask for this, you can ignore this email.');
    }
}
