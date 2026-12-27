<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Server;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells admins a customer ordered a server, and whether they have to confirm it. */
class ServerOrderedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Server $server, public ?string $waitsBecause) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $server = $this->server;
        $waits = $this->waitsBecause !== null;
        $mail = (new MailMessage)
            ->subject('[Lifna] ' . ($waits ? "Confirm a server order: {$server->name}" : "Creating a server: {$server->name}"))
            ->greeting($waits ? 'A server order needs you' : 'A customer ordered a server')
            ->line(($server->user->email ?? 'A customer') . " ordered {$server->name}: {$server->provider_server_type} at {$server->providerLabel()} in {$server->provider_location}, £" . number_format((int) $server->monthly_price_pence / 100, 2) . ' a month.');

        return $mail
            ->line($waits ? "{$this->waitsBecause} The customer can't add a site until you confirm it." : 'Lifna is creating it now. There is nothing for you to do.')
            ->action('View servers', route('admin.servers'));
    }
}
