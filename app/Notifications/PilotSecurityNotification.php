<?php

namespace App\Notifications;

use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Services\PilotReasonSummarizer;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

abstract class PilotSecurityNotification extends Notification
{
    use Queueable;

    private const int ADVISORIES_PER_PACKAGE = 5;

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
        $reason = app(PilotReasonSummarizer::class)->summarize($content['reason']);

        return (new MailMessage)
            ->subject('[Lifna] ' . ucfirst($subject) . (str_starts_with($status, 'major upgrade') ? ' for ' : ' — ') . $site->name)
            ->markdown('mail.pilot-security-update', [
                ...$content,
                'site' => $site,
                'reason' => $reason['summary'] ?? null,
                'reason_trimmed' => $reason['trimmed'] ?? false,
                'packages' => $this->packages(),
                'severity_label' => $severityLabel,
                'urgent' => $this->task->isUrgent(),
                'config_changes' => $this->task->changedConfiguration(),
                'major_upgrades' => $this->task->majorUpgrades(),
                'pull_request_url' => $this->task->pull_request_url,
                'run_url' => $runUrl,
            ]);
    }

    /**
     * One entry per package, most severe first, so twenty advisories for one module read as one update.
     *
     * @return list<array{name: string, count: int, severity: string, breakdown: string, from: string|null, to: string|null, advisories: list<array{severity: string, title: string, label: string, url: string|null}>, more: int}>
     */
    private function packages(): array
    {
        $groups = [];
        foreach ($this->task->advisoryFindings() as $finding) {
            $groups[$finding->package][] = $finding;
        }

        $packages = [];
        foreach ($groups as $package => $findings) {
            usort($findings, fn (SecurityFinding $a, SecurityFinding $b): int => $b->severityRank() <=> $a->severityRank());
            $breakdown = [];
            foreach ($findings as $finding) {
                $label = $this->severityLabel($finding);
                $breakdown[$label] = ($breakdown[$label] ?? 0) + 1;
            }
            $installed = $this->knownVersions($findings, 'installed_version');
            $fixed = $this->knownVersions($findings, 'fixed_version');
            $highestFixed = null;
            foreach ($fixed as $version) {
                if ($highestFixed === null || version_compare($version, $highestFixed, '>')) {
                    $highestFixed = $version;
                }
            }

            $packages[] = [
                'rank' => $findings[0]->severityRank(),
                'entry' => [
                    'name' => (string) $package,
                    'count' => count($findings),
                    'severity' => $this->severityLabel($findings[0]),
                    'breakdown' => implode(', ', array_map(fn (string $label, int $count): string => $count . ' ' . strtolower($label), array_keys($breakdown), $breakdown)),
                    'from' => count($installed) === 1 ? $installed[0] : null,
                    'to' => $highestFixed,
                    'advisories' => array_map(fn (SecurityFinding $finding): array => [
                        'severity' => $this->severityLabel($finding),
                        'title' => $finding->shortTitle(),
                        'label' => (string) ($finding->cve ?: $finding->advisory_id),
                        'url' => $finding->advisory_url,
                    ], array_slice($findings, 0, self::ADVISORIES_PER_PACKAGE)),
                    'more' => max(0, count($findings) - self::ADVISORIES_PER_PACKAGE),
                ],
            ];
        }

        usort($packages, fn (array $a, array $b): int => [$b['rank'], $a['entry']['name']] <=> [$a['rank'], $b['entry']['name']]);

        return array_column($packages, 'entry');
    }

    private function severityLabel(SecurityFinding $finding): string
    {
        $severity = $finding->normalisedSeverity();

        return $severity === 'unrated' ? 'Not rated' : ucfirst($severity);
    }

    /**
     * @param  list<SecurityFinding>  $findings
     * @return list<string>
     */
    private function knownVersions(array $findings, string $column): array
    {
        $versions = [];
        foreach ($findings as $finding) {
            $version = $finding->getAttribute($column);
            if (is_string($version) && $version !== '') {
                $versions[] = $version;
            }
        }

        return array_values(array_unique($versions));
    }
}
