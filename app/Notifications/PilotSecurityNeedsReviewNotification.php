<?php

namespace App\Notifications;

use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PilotSecurityNeedsReviewNotification extends Notification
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
        $site = $this->task->site;
        $finding = $this->task->finding;
        if (! $site instanceof Site || ! $finding instanceof SecurityFinding) {
            return (new MailMessage)
                ->subject('[Lifna] Security update needs review')
                ->line('A Pilot security update needs manual review.');
        }

        return (new MailMessage)
            ->subject("[Lifna] Security update needs review — {$site->name}")
            ->line("Pilot could not safely prepare {$finding->package} after a bounded set of attempts.")
            ->line('Production was not changed. Review the validation evidence before proceeding manually.')
            ->action('Review evidence', route('security-updates.show', [$site->slug, $this->task]));
    }
}
