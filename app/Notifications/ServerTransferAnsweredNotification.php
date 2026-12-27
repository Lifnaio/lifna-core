<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ServerTransferAnsweredNotification extends Notification
{
    use Queueable;

    public function __construct(public string $serverName, public string $recipientName, public bool $accepted) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting('Hi,');

        return $this->accepted
            ? $mail->subject("{$this->recipientName} accepted {$this->serverName}")
                ->line("{$this->recipientName} now owns **{$this->serverName}** and the sites on it. Lifna stops billing you for the server from today.")
            : $mail->subject("{$this->recipientName} declined {$this->serverName}")
                ->line("{$this->recipientName} turned down **{$this->serverName}**. It stays with you and nothing has changed.")
                ->action('See your servers', route('servers.index'));
    }
}
