<?php

namespace App\Notifications;

use App\Services\EmailSignupService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailSignupLinkNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly string $url) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Finish creating your ' . config()->string('app.name') . ' account')
            ->greeting('Hi,')
            ->line('Click below to confirm your email address and choose a password.')
            ->action('Create my account', $this->url)
            ->line('The link works for ' . EmailSignupService::LINK_EXPIRES_IN_MINUTES . ' minutes. If you didn\'t ask for it, you can ignore this email.');
    }
}
