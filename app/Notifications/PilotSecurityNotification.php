<?php

namespace App\Notifications;

use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Services\PilotReasonSummarizer;
use Illuminate\Support\Collection;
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
        return $this->task->advisoryFindings()
            ->groupBy('package')
            ->map(function (Collection $findings, string $package): array {
                $sorted = $findings->sortByDesc(fn (SecurityFinding $finding): int => $finding->severityRank())->values();
                $top = $sorted->first();
                assert($top instanceof SecurityFinding);

                return [
                    'name' => $package,
                    'count' => $sorted->count(),
                    'rank' => $top->severityRank(),
                    'severity' => $this->severityLabel($top),
                    'breakdown' => $sorted->countBy(fn (SecurityFinding $finding): string => $this->severityLabel($finding))
                        ->map(fn (int $count, string $label): string => $count . ' ' . strtolower($label))
                        ->implode(', '),
                    'from' => $this->singleVersion($sorted->pluck('installed_version')),
                    'to' => $this->highestVersion($sorted->pluck('fixed_version')),
                    'advisories' => $sorted->take(self::ADVISORIES_PER_PACKAGE)->map(fn (SecurityFinding $finding): array => [
                        'severity' => $this->severityLabel($finding),
                        'title' => $finding->shortTitle(),
                        'label' => $finding->cve ?: $finding->advisory_id,
                        'url' => $finding->advisory_url,
                    ])->all(),
                    'more' => max(0, $sorted->count() - self::ADVISORIES_PER_PACKAGE),
                ];
            })
            ->sortBy(fn (array $package): string => (4 - $package['rank']) . $package['name'])
            ->map(fn (array $package): array => collect($package)->except('rank')->all())
            ->values()
            ->all();
    }

    private function severityLabel(SecurityFinding $finding): string
    {
        $severity = $finding->normalisedSeverity();

        return $severity === 'unrated' ? 'Not rated' : ucfirst($severity);
    }

    /** @param Collection<int, mixed> $versions */
    private function singleVersion(Collection $versions): ?string
    {
        $known = $versions->filter(fn (mixed $version): bool => is_string($version) && $version !== '')->unique();

        return $known->count() === 1 ? $known->first() : null;
    }

    /** @param Collection<int, mixed> $versions */
    private function highestVersion(Collection $versions): ?string
    {
        $known = $versions->filter(fn (mixed $version): bool => is_string($version) && $version !== '');

        return $known->sort(fn (string $a, string $b): int => version_compare($a, $b))->last();
    }
}
