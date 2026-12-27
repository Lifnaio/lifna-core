<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Server;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A Pod went offline or is short of disk or memory, or has recovered from it. */
class PodAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Server $server,
        public string $kind,
        public ?string $detail,
        public bool $resolved = false,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = $this->server->name;
        $what = match ($this->kind) {
            'offline' => 'is offline',
            'disk' => 'is running out of disk space',
            'memory' => 'is running out of memory',
            default => 'needs attention',
        };
        $greeting = is_string($notifiable->name ?? null) ? "Hi {$notifiable->name}," : 'Hi,';
        $isAdmin = $notifiable instanceof User && $notifiable->hasRole('admin');
        $url = $isAdmin ? route('admin.servers') : route('servers.index');

        if ($this->resolved) {
            $back = match ($this->kind) {
                'offline' => 'is checking in again',
                'disk' => 'has enough disk space again',
                'memory' => 'is back to normal memory use',
                default => 'is back to normal',
            };

            return (new MailMessage)
                ->subject("[Lifna] Resolved: {$name} {$back}")
                ->greeting($greeting)
                ->line("{$name} {$back}. Nothing more to do.")
                ->action('View servers', $url);
        }

        $advice = match ($this->kind) {
            'offline' => 'Sites on it may be down. Check the server in the provider console, or run `systemctl status lifna-pod` on it.',
            'disk' => 'Sites will start failing when it fills up. Remove old backups or unused environments, or move the server to a bigger size.',
            'memory' => 'Sites will slow down or be restarted by the kernel. Move some sites to another Pod or resize the server.',
            default => '',
        };

        return (new MailMessage)
            ->error()
            ->subject("[Lifna] {$name} {$what}")
            ->greeting($greeting)
            ->line("{$name} {$what}. {$this->detail}")
            ->line($advice)
            ->action('View servers', $url);
    }
}
