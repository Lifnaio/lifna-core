<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The parts of a site's overview below "Site status": the latest deployment, the last day's performance,
 * the things waiting for a person, and what changed recently. Everything comes from records the app already keeps.
 */
class SiteOverview
{
    public function __construct(private readonly PerformanceService $performance) {}

    /** @return array{status: string, tone: string, title: string, environment: string, hash: ?string, by: string, when: ?string, duration: ?string, href: string}|null */
    public function latestDeployment(Site $site): ?array
    {
        $deployment = Deployment::query()
            ->where('site_id', $site->id)
            ->whereNotIn('status', ['queued'])
            ->with(['environment', 'triggeredBy'])
            ->latest('id')
            ->first();

        if (! $deployment instanceof Deployment) {
            return null;
        }

        [$tone, $status] = match ($deployment->status) {
            'success', 'deployed' => ['success', 'Succeeded'],
            'failed' => ['danger', 'Failed'],
            'running', 'deploying' => ['info', 'Deploying'],
            'superseded' => ['neutral', 'Superseded'],
            default => ['neutral', ucfirst((string) $deployment->status)],
        };
        $environment = $deployment->environment;
        $user = $deployment->triggeredBy;
        $who = $user instanceof User ? $user->name : null;
        $verb = $deployment->trigger === 'auto' ? 'pushed' : 'released';
        $at = $deployment->finished_at ?? $deployment->started_at ?? $deployment->created_at;

        return [
            'status' => $status,
            'tone' => $tone,
            'title' => $this->firstLine($deployment->commit_message) ?? 'Deploy of ' . ($deployment->branch ?? 'the latest code'),
            'environment' => $environment instanceof Environment ? $this->environmentLabel($environment) : 'Deleted environment',
            'hash' => $deployment->commit_hash ? substr($deployment->commit_hash, 0, 7) : null,
            'by' => $who ? $verb . ' by ' . $who : ($deployment->trigger === 'auto' ? 'started by a push' : 'started by Lifna'),
            'when' => $at instanceof CarbonInterface ? $at->diffForHumans() : null,
            'duration' => $deployment->duration_seconds ? $this->duration($deployment->duration_seconds) : null,
            'href' => route('deployments.show', [$site->slug, $deployment->id]),
        ];
    }

    /** @return array{requests: int, median_ms: ?int, server_errors: int, error_rate: ?float}|null */
    public function performance(Site $site): ?array
    {
        $production = $site->productionEnvironment;

        if (! $this->performance->enabled() || ! $production instanceof Environment) {
            return null;
        }

        $summary = $this->performance->summary($production, 24);

        return [
            'requests' => $summary['requests'],
            'median_ms' => $summary['p50_ms'],
            'server_errors' => $summary['server_errors'],
            'error_rate' => $summary['error_rate'],
        ];
    }

    /**
     * Security updates that are tested and waiting for a person, most severe first.
     *
     * @return array<int, array{title: string, severity: ?string, detail: string, review: string, preview: ?string}>
     */
    public function securityReviews(Site $site): array
    {
        $order = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];

        return PilotTask::query()
            ->where('site_id', $site->id)
            ->whereIn('state', [PilotTaskState::ReadyForReview->value, PilotTaskState::NeedsReview->value])
            ->with(['finding', 'findings', 'environment'])
            ->get()
            ->sortByDesc(fn (PilotTask $task): int => $order[$task->highestSeverity() ?? ''] ?? 0)
            ->map(function (PilotTask $task) use ($site): array {
                $environment = $task->environment;

                return [
                    'title' => $task->packageSummary(),
                    'severity' => $task->highestSeverity(),
                    'detail' => $task->state === PilotTaskState::NeedsReview
                        ? 'Needs a closer look before it can merge'
                        : 'Tested on its own copy of the site, checks passed',
                    'review' => route('security-updates.show', [$site->slug, $task->id]),
                    'preview' => $environment instanceof Environment && $environment->status === 'active'
                        ? route('environments.open', [$site->slug, $environment->slug])
                        : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Recent actions as timeline entries. The timeline marks each one done, in progress, failed or needing attention.
     *
     * @return array<int, array{title: string, status: string, label: ?string, time: string, detail: ?string}>
     */
    public function recent(Site $site, int $limit = 6): array
    {
        return Action::query()
            ->where('site_id', $site->id)
            ->with('environment')
            ->latest('id')
            ->take($limit)
            ->get()
            ->map(function (Action $action): array {
                [$status, $label] = match ($action->tone) {
                    'failed' => ['failed', null],
                    'running' => ['current', null],
                    'warning' => ['warning', $action->type === 'code_push' ? 'Waiting' : null],
                    default => ['done', null],
                };
                $environment = $action->environment;
                $message = $action->message && $action->message !== $action->activity_title ? $this->firstLine($action->message) : null;
                $detail = collect([$environment instanceof Environment ? $this->environmentLabel($environment) : null, $message])->filter()->join(' · ');

                return [
                    'title' => $action->activity_title,
                    'status' => $status,
                    'label' => $label,
                    'time' => $action->created_at?->diffForHumans() ?? '',
                    'detail' => $detail !== '' ? $detail : null,
                ];
            })
            ->all();
    }

    public function environmentLabel(Environment $environment): string
    {
        return match ($environment->type) {
            'production' => 'Production',
            'development' => 'Test',
            'preview' => 'Preview: ' . $environment->name,
            'update' => 'Security update copy',
            default => $environment->name,
        };
    }

    private function firstLine(?string $text): ?string
    {
        $line = trim(strtok((string) $text, "\n") ?: '');

        return $line !== '' ? str($line)->limit(90)->toString() : null;
    }

    private function duration(int $seconds): string
    {
        return $seconds < 60 ? $seconds . ' s' : intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s';
    }
}
