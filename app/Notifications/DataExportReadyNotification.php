<?php

namespace App\Notifications;

use App\Models\DataExportRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DataExportReadyNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly DataExportRequest $export) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('[Lifna] Your export is ready')
            ->line('Your requested site export is ready to download.')
            ->action('View export', route('exports.show', $this->export))
            ->line('Sign in to Lifna to download your export.');
    }
}
