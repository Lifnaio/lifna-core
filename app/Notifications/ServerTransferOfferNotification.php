<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ServerTransfer;
use App\Services\ServerTransferService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ServerTransferOfferNotification extends Notification
{
    use Queueable;

    public function __construct(public ServerTransfer $transfer, private readonly string $token) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $server = $this->transfer->server->name ?? 'a server';
        $from = $this->transfer->requester->name ?? 'Someone';

        return (new MailMessage)
            ->subject("{$from} wants to hand you {$server} on " . config()->string('app.name'))
            ->greeting('Hi,')
            ->line("{$from} is offering you the server **{$server}** and the sites on it.")
            ->line('If you accept, you own the server and its sites, and you are billed for it from that day. Nothing changes until you do.')
            ->action('Look at the offer', route('server-offers.show', $this->token))
            ->line('The link works for ' . ServerTransferService::EXPIRES_IN_DAYS . ' days. If you weren\'t expecting it, you can ignore this email.');
    }
}
