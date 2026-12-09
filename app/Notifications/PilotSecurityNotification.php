<?php

namespace App\Notifications;

use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

abstract class PilotSecurityNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly PilotTask $task) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @param  array{heading: string, intro: string, reason_label: string, reason: string|null, notes: list<string>, action_text: string}  $content
     */
    protected function pilotMail(string $status, array $content): MailMessage
    {
        $site = $this->task->site;
        $severity = $this->task->highestSeverity();
        $severityLabel = $severity ? str($severity)->headline()->toString() : null;
        // Major upgrades lead with the warning; the severity moves after it so both stay visible.
        $subject = str_starts_with($status, 'major upgrade')
            ? ucfirst($status) . ' — ' . trim(($severityLabel ?? '') . ' security update')
            : trim(($severityLabel ?? '') . ' security update ' . $status);

        if (! $site instanceof Site) {
            return (new MailMessage)
                ->subject('[Lifna] ' . ucfirst($subject))
                ->line($content['intro']);
        }

        $runUrl = route('security-updates.show', [$site->slug, $this->task]);

        return (new MailMessage)
            ->subject('[Lifna] ' . ucfirst($subject) . (str_starts_with($status, 'major upgrade') ? ' for ' : ' — ') . $site->name)
            ->markdown('mail.pilot-security-update', [
                ...$content,
                'site' => $site,
                'findings' => $this->task->advisoryFindings()->map(fn (SecurityFinding $finding): array => [
                    'package' => $finding->package,
                    'from' => $finding->installed_version,
                    'to' => $finding->fixed_version,
                    'severity' => $finding->severity ? str($finding->severity)->headline()->toString() : 'Not rated',
                    'advisory' => $finding->cve ?: $finding->advisory_id,
                    'advisory_url' => $finding->advisory_url,
                    // A pipe would end the markdown table cell early.
                    'title' => str_replace('|', '/', (string) $finding->title),
                ])->values()->all(),
                'severity_label' => $severityLabel,
                'urgent' => $this->task->isUrgent(),
                'config_changes' => $this->task->changedConfiguration(),
                'major_upgrades' => $this->task->majorUpgrades(),
                'pull_request_url' => $this->task->pull_request_url,
                'run_url' => $runUrl,
            ]);
    }
}
