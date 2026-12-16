<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Server;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells a server's owner that auto resize moved it to a bigger size, or tried to and failed. */
class ServerResizedNotification extends Notification
{
    use Queueable;

    public function __construct(public Server $server, public string $from, public string $to, public ?string $error = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = is_string($notifiable->name ?? null) ? $notifiable->name : 'there';
        $mail = (new MailMessage)->greeting("Hi {$name},");

        if ($this->error !== null) {
            return $mail->error()
                ->subject("[Lifna] Couldn't resize {$this->server->name}")
                ->line("{$this->server->name} has been short of room, so Lifna tried to move it from {$this->from} to {$this->to}. The resize didn't go through and the server is still {$this->from}.")
                ->line('Lifna will try again in your next resize window. You can also resize it yourself from the Servers page.')
                ->action('View servers', route('servers.index'));
        }

        $price = $this->server->monthly_price_pence !== null ? ' It now costs £' . number_format($this->server->monthly_price_pence / 100, 2) . ' a month.' : '';

        return $mail
            ->subject("[Lifna] {$this->server->name} was resized to {$this->to}")
            ->line("{$this->server->name} has been short of memory or CPU, so Lifna moved it from {$this->from} to {$this->to} during your resize window.{$price}")
            ->line('You can change its size or turn auto resize off on the Servers page.')
            ->action('View servers', route('servers.index'));
    }
}
