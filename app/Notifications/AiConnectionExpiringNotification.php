<?php

namespace App\Notifications;

use App\Models\McpGrant;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AiConnectionExpiringNotification extends Notification
{
    use Queueable;

    public function __construct(public McpGrant $grant, public int $daysLeft) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = $this->grant->client->name ?? 'An AI assistant';
        $date = $this->grant->expires_at?->toFormattedDateString() ?? 'soon';
        $mail = (new MailMessage)->greeting('Hi ' . ($notifiable->name ?? 'there') . ',');

        if ($this->daysLeft <= 0) {
            return $mail
                ->subject("[Lifna] {$app} is no longer connected")
                ->line("{$app}'s connection to your Lifna account expired on {$date}, so it can no longer see your sites.")
                ->line('Connections last 12 months at most. Connect it again from the app if you still use it.')
                ->action('See your connections', route('account.show', ['tab' => 'connected']));
        }

        return $mail
            ->subject("[Lifna] {$app}'s access ends in {$this->daysLeft} days")
            ->line("{$app}'s connection to your Lifna account ends on {$date}.")
            ->line('Connections last 12 months at most. After that it can no longer see your sites until you connect it again from the app.')
            ->action('See your connections', route('account.show', ['tab' => 'connected']));
    }
}
