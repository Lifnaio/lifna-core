<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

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
        // Production only: a preview's deploy says nothing about what visitors get.
        $deployment = Deployment::query()
            ->where('site_id', $site->id)
            ->whereIn('environment_id', Environment::query()->select('id')->where('site_id', $site->id)->where('type', 'production'))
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
            'running', 'pending', 'deploying' => ['info', 'Deploying'],
            'cancelled' => ['neutral', $deployment->replacedById() === null ? 'Cancelled' : 'Replaced'],
            'superseded' => ['neutral', 'Replaced'],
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
     * Security updates waiting for a person, most severe first: tested ones to review, and blocked ones Lifna had to stop.
     *
     * @return array<int, array{heading: string, blocked: bool, title: string, severity: ?string, detail: string, review: string, preview: ?string}>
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

                $blocked = $task->state === PilotTaskState::NeedsReview;

                return [
                    'heading' => $blocked ? 'Security update blocked' : 'Security update ready to review',
                    'blocked' => $blocked,
                    'title' => $task->packageSummary(),
                    'severity' => $task->highestSeverity(),
                    'detail' => $blocked
                        ? 'Lifna stopped and needs someone to look at it'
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
     * Recent activity as timeline entries, newest first. Deployments come from their own records, so every recorded
     * deployment shows (including a first one that failed), and deploy actions are left out to avoid listing it twice.
     *
     * Pass an environment to see only what happened there (the environment page uses this).
     *
     * @return array<int, array{title: string, status: string, label: ?string, time: string, detail: ?string, href: ?string}>
     */
    public function recent(Site $site, int $limit = 6, ?Environment $environment = null): array
    {
        $actions = Action::query()
            ->where('site_id', $site->id)
            ->when($environment instanceof Environment, fn (Builder $query): Builder => $query->where('environment_id', $environment?->id))
            ->where('type', '!=', 'deploy')
            // Scheduled cron runs every few minutes; only a failed one is news here (All activity lists the rest).
            ->where(fn (Builder $query): Builder => $query->where('type', '!=', 'cron')->orWhere('status', '!=', 'success'))
            ->with('environment')
            ->latest('id')
            ->take($limit)
            ->get()
            ->map(function (Action $action) use ($site): array {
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
                    'href' => route('actions.show', [$site->slug, $action->id]),
                    'at' => $action->created_at?->getTimestamp() ?? 0,
                    'title' => $action->activity_title,
                    'status' => $status,
                    'label' => $label,
                    'time' => $action->created_at?->diffForHumans() ?? '',
                    'detail' => $detail !== '' ? $detail : null,
                ];
            });

        $deployments = Deployment::query()
            ->where('site_id', $site->id)
            ->when($environment instanceof Environment, fn (Builder $query): Builder => $query->where('environment_id', $environment?->id))
            ->with('environment')
            ->latest('id')
            ->take($limit)
            ->get()
            ->map(function (Deployment $deployment) use ($site): array {
                $environment = $deployment->environment;
                $where = $environment instanceof Environment ? $this->environmentLabel($environment) : 'a deleted environment';
                [$status, $label, $title] = match ($deployment->status) {
                    'success', 'deployed' => ['done', null, 'Deployed to ' . $where],
                    'failed' => ['failed', null, 'Deploy to ' . $where . ' failed'],
                    'running', 'deploying', 'pending' => ['current', null, 'Deploying to ' . $where],
                    'queued' => ['warning', 'Waiting', 'Deploy to ' . $where . ' waiting for release'],
                    'superseded' => ['done', null, 'Deploy to ' . $where . ' replaced by a newer one'],
                    default => ['done', null, 'Deploy to ' . $where . ': ' . $deployment->status],
                };
                $at = $deployment->finished_at ?? $deployment->started_at ?? $deployment->created_at;
                $detail = collect([
                    $this->firstLine($deployment->commit_message),
                    $deployment->commit_hash ? substr($deployment->commit_hash, 0, 7) : null,
                    $deployment->duration_seconds ? $this->duration($deployment->duration_seconds) : null,
                ])->filter()->join(' · ');

                return [
                    'href' => route('deployments.show', [$site->slug, $deployment->id]),
                    'at' => $at instanceof CarbonInterface ? $at->getTimestamp() : 0,
                    'title' => $title,
                    'status' => $status,
                    'label' => $label,
                    'time' => $at instanceof CarbonInterface ? $at->diffForHumans() : '',
                    'detail' => $detail !== '' ? $detail : null,
                ];
            });

        return $actions->concat($deployments)
            ->sortByDesc('at')
            ->take($limit)
            ->map(fn (array $entry): array => ['title' => $entry['title'], 'status' => $entry['status'], 'label' => $entry['label'], 'time' => $entry['time'], 'detail' => $entry['detail'], 'href' => $entry['href']])
            ->values()
            ->all();
    }

    /**
     * Environments that are running but have never deployed successfully, keyed by id, with the words to show
     * instead of "Live": a container can be up without anything of the site's on it yet.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function notLiveEnvironments(Site $site): array
    {
        $succeeded = Deployment::query()->where('site_id', $site->id)->where('status', 'success')->distinct()->pluck('environment_id')->all();
        $states = [];

        foreach (Deployment::query()->where('site_id', $site->id)->whereNotIn('environment_id', $succeeded)->latest('id')->get(['environment_id', 'status']) as $deployment) {
            if (! isset($states[$deployment->environment_id])) {
                $states[$deployment->environment_id] = $deployment->status === 'failed' ? ['danger', 'First deploy failed'] : ['neutral', 'Not live yet'];
            }
        }

        // Production with the Drupal installer still to run, and nothing deployed: it serves the setup page, not the site.
        $production = Environment::query()->where('site_id', $site->id)->where('type', 'production')->first();
        if ($production instanceof Environment && $production->drupal_installed_at === null && ! isset($states[$production->id])
            && $site->status === 'active' && ! Deployment::query()->where('environment_id', $production->id)->exists()) {
            $states[$production->id] = ['warning', 'Setup not finished'];
        }

        return $states;
    }

    /**
     * The facts at the top of an environment's page. They read the deployment records, so an environment that has
     * never deployed successfully is not called live, and one filled by a copy says where its code came from.
     *
     * @return list<array{label: string, value: string, hint: string|null, mono: false}>
     */
    public function environmentStats(Site $site, Environment $env): array
    {
        [, $status] = $this->environmentState($env, $this->notLiveEnvironments($site));
        $statusHint = match (true) {
            $env->status !== 'active' => $env->health_message,
            $status === 'Setup not finished' => 'Visitors see the Drupal installer',
            ! in_array($status, ['Live', 'Running'], true) => 'Nothing of the site is served yet',
            // A passing check reads the same every time, so only a failing one is worth its own words.
            $env->health_ok === false && filled($env->health_message) => $env->health_message,
            $env->last_health_check_at === null => 'No health check yet',
            default => 'Health checks passing',
        };

        // A push waiting for release has not deployed, so it only counts when nothing has.
        $deployments = Deployment::query()->where('environment_id', $env->id)->latest('id');
        $deployment = (clone $deployments)->where('status', '!=', 'queued')->first() ?? $deployments->first();
        $copy = $deployment instanceof Deployment ? null : $env->actions()->where('type', 'sync')->where('status', 'success')->latest('id')->first();
        $copiedFrom = $copy instanceof Action ? Environment::query()->withTrashed()->whereKey($copy->metadata['source_id'] ?? $env->source_environment_id)->first() : null;
        [$deploy, $deployHint] = match (true) {
            $deployment instanceof Deployment => [
                match ($deployment->status) {
                    'success', 'deployed' => 'Succeeded',
                    'failed' => 'Failed',
                    'queued' => 'Waiting for release',
                    'superseded' => 'Replaced',
                    default => 'In progress',
                },
                Carbon::make($deployment->finished_at ?? $deployment->created_at)?->diffForHumans(),
            ],
            $copy instanceof Action => ['Not deployed yet', 'Copied from ' . ($copiedFrom?->label() ?? 'another environment') . ' ' . $copy->created_at?->diffForHumans()],
            default => ['Not deployed yet', null],
        };

        $backup = Backup::query()->where('environment_id', $env->id)->where('status', 'complete')->latest('id')->first();

        return [
            ['label' => 'Status', 'value' => $status, 'hint' => $statusHint, 'mono' => false],
            ['label' => 'Branch', 'value' => (string) $env->branch, 'hint' => $env->isManualDeploy() ? 'Pushes wait for release' : 'Deploys on every push', 'mono' => false],
            ['label' => 'Last deploy', 'value' => $deploy, 'hint' => $deployHint, 'mono' => false],
            [
                'label' => 'Last backup',
                'value' => $backup?->created_at?->diffForHumans() ?? 'None yet',
                'hint' => $backup?->created_at?->lte(now()->subDay()) ? 'More than a day old' : null,
                'mono' => false,
            ],
        ];
    }

    /**
     * The one wording for an environment's state. Only Production is "Live": a test or preview copy that works is
     * "Running", so nobody mistakes it for the public site.
     *
     * @param  array<int, array{0: string, 1: string}>  $notLive  From notLiveEnvironments().
     * @return array{0: string, 1: string} A tone (success, warning, danger, running or neutral) and the words.
     */
    public function environmentState(Environment $environment, array $notLive = []): array
    {
        $state = match ($environment->status) {
            'active' => $notLive[$environment->id] ?? ['success', $environment->isProduction() ? 'Live' : 'Running'],
            'provisioning' => ['running', 'Being created'],
            'deploying' => ['running', 'Deploying'],
            'syncing' => ['running', 'Copying data'],
            'failed' => ['danger', 'Failed'],
            default => ['neutral', ucfirst(str_replace('_', ' ', (string) $environment->status))],
        };

        return $environment->isProduction() || $state[1] !== 'Not live yet' ? $state : [$state[0], 'Not deployed yet'];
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
