<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\FeatureRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class FeatureRequestedNotification extends Notification
{
    use Queueable;

    public function __construct(public FeatureRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("[Lifna] Feature request: {$this->request->title}")
            ->greeting('New feature request')
            ->line($this->request->title)
            ->line($this->request->details)
            ->action('Review the request', route('admin.feature-requests.index'));
    }
}
