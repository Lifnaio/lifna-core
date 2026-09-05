<?php

namespace App\Notifications;

use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PilotSecurityReadyNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly PilotTask $task) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $finding = $this->task->finding;
        $site = $this->task->site;
        if (! $finding instanceof SecurityFinding || ! $site instanceof Site) {
            return (new MailMessage)
                ->subject('[Lifna] Security update ready for review')
                ->line('A Pilot security update is ready for review.');
        }

        return (new MailMessage)
            ->subject("[Lifna] Security update ready for review — {$site->name}")
            ->line("Pilot prepared and tested {$finding->package} for {$finding->advisory_id}.")
            ->line('Severity: ' . ($finding->severity ?: 'not supplied'))
            ->line('CI: ' . str($this->task->ci_status ?: 'not configured')->headline())
            ->line('This update has not been deployed to production.')
            ->action('Review update', route('security-updates.show', [$site->slug, $this->task]));
    }
}
