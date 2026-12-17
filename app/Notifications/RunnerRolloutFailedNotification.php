<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A rollout onto a new runner image stopped because a site failed to come back. */
class RunnerRolloutFailedNotification extends Notification
{
    use Queueable;

    public function __construct(public string $report) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $greeting = is_string($notifiable->name ?? null) ? "Hi {$notifiable->name}," : 'Hi,';
        $failures = collect(explode("\n", $this->report))
            ->filter(fn (string $line): bool => str_contains($line, 'unhealthy') || str_contains($line, 'Could not') || str_contains($line, 'failed') || str_contains($line, 'Failed'))
            ->take(10);

        $mail = (new MailMessage)
            ->error()
            ->subject('[Lifna] Runner rollout stopped')
            ->greeting($greeting)
            ->line('Moving sites onto the new runner image ran into a problem, so the rollout stopped before restarting any more sites.');

        foreach ($failures as $line) {
            $mail->line($line);
        }

        return $mail
            ->line('Sites that were not reached keep running on their current image. Fix the failing site, then press Roll out now on the Servers page.')
            ->action('View servers', route('admin.servers'));
    }
}
