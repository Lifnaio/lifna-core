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
        $finding = $this->task->advisoryFindings()->first();
        $site = $this->task->site;
        if (! $finding instanceof SecurityFinding || ! $site instanceof Site) {
            return (new MailMessage)
                ->subject('[Lifna] Security update ready for review')
                ->line('A Pilot security update is ready for review.');
        }

        $majorUpgrades = $this->task->majorUpgrades();
        $message = (new MailMessage)
            ->subject(($majorUpgrades !== [] ? '[Lifna] Major upgrade needs careful review — ' : '[Lifna] Security update ready for review — ') . $site->name)
            ->line('Pilot prepared and tested updates for ' . $this->task->advisoryFindings()->pluck('package')->unique()->implode(', ') . '.');
        if ($majorUpgrades !== []) {
            $message->line('Only a new major version fixes this advisory, so Pilot upgraded: ' . implode('; ', $majorUpgrades) . '.')
                ->line('Major versions can change behaviour. Check the upgrade notes and test the affected features before merging. This pull request will not be merged automatically.');
        }

        return $message
            ->line('The preview is inactive. Review and merge the code, or start the preview manually in Lifna.')
            ->line('Severity: ' . ($finding->severity ?: 'not supplied'))
            ->line('CI: ' . str($this->task->ci_status ?: 'not configured')->headline())
            ->line('This update has not been deployed to production.')
            ->action('Review update', route('security-updates.show', [$site->slug, $this->task]));
    }
}
