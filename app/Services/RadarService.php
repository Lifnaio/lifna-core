<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Radar is a site's monitoring home: errors, response times and logs for every environment on one page.
 */
class RadarService
{
    public const array RANGES = [24 => 'Last 24 hours', 72 => 'Last 3 days', 168 => 'Last 7 days'];

    private const int SUMMARY_HOURS = 24;

    public function __construct(
        private readonly PerformanceService $performance,
        private readonly UptimeMonitorService $uptime,
    ) {}

    public function enabled(): bool
    {
        if (config()->boolean('lifna.error_tracking.enabled') || $this->uptime->enabled()) {
            return true;
        }

        return $this->performance->enabled();
    }

    /**
     * Security update environments are Lifna's own scratch copies, so they never show on Radar.
     *
     * @return Collection<int, Environment>
     */
    public function environments(Site $site): Collection
    {
        return Environment::query()
            ->where('site_id', $site->id)
            ->where('type', '!=', 'update')
            ->get()
            ->sortBy(fn (Environment $env): string => ($env->isProduction() ? '0' : ($env->isPreview() ? '2' : '1')) . $env->name)
            ->values();
    }

    /**
     * @return list<array{env: Environment, open_issues: int}>
     */
    public function overview(Site $site, ?Environment $opened = null): array
    {
        $environments = $this->environments($site);
        // A security update's copy only shows while it is the one being looked at.
        if ($opened instanceof Environment && ! $environments->contains('id', $opened->id)) {
            $environments->push($opened);
        }
        $trackErrors = config()->boolean('lifna.error_tracking.enabled');

        $issueCounts = $trackErrors
            ? ErrorIssue::query()
                ->whereIn('environment_id', $environments->pluck('id'))
                ->where('status', ErrorIssue::STATUS_OPEN)
                ->toBase()
                ->selectRaw('environment_id, count(*) as open_total')
                ->groupBy('environment_id')
                ->get()
                ->keyBy('environment_id')
            : collect();

        return array_values($environments->map(function (Environment $env) use ($issueCounts): array {
            $counts = $issueCounts->get($env->id);

            return [
                'env' => $env,
                'open_issues' => (int) ($counts->open_total ?? 0),
            ];
        })->all());
    }

    public function securityUpdateCount(Site $site): int
    {
        return $site->openPilotTasks()->count();
    }

    /** @return Collection<int, Deployment> */
    public function recentDeployments(Environment $env, int $limit = 5): Collection
    {
        return Deployment::query()
            ->where('environment_id', $env->id)
            ->latest()
            ->limit($limit)
            ->get();
    }

    /**
     * Error events per hour, oldest first, lined up with PerformanceService::summary()'s series.
     *
     * @return list<int>
     */
    public function errorEventSeries(Environment $env, int $hours): array
    {
        $from = CarbonImmutable::now()->startOfHour()->subHours($hours - 1);
        $bucket = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m-%d %H:00:00', error_events.created_at)"
            : "DATE_FORMAT(error_events.created_at, '%Y-%m-%d %H:00:00')";

        $counts = config()->boolean('lifna.error_tracking.enabled')
            ? DB::table('error_events')
                ->join('error_issues', 'error_issues.id', '=', 'error_events.error_issue_id')
                ->where('error_issues.environment_id', $env->id)
                ->where('error_events.created_at', '>=', $from)
                ->selectRaw($bucket . ' as hour, count(*) as total')
                ->groupBy('hour')
                ->pluck('total', 'hour')
            : collect();

        $series = [];
        for ($i = 0; $i < $hours; $i++) {
            $key = $from->addHours($i)->format('Y-m-d H:00:00');
            $count = $counts[$key] ?? 0;
            $series[] = is_numeric($count) ? (int) $count : 0;
        }

        return $series;
    }

    /**
     * Open issues seen in the last day, on one environment or across the site.
     */
    public function activeIssueCount(Site $site, ?Environment $environment = null): int
    {
        if (! config()->boolean('lifna.error_tracking.enabled')) {
            return 0;
        }

        return ErrorIssue::query()
            ->whereHas('environment', fn ($query) => $query->where('site_id', $site->id)->where('type', '!=', 'update'))
            ->when($environment instanceof Environment, fn ($query) => $query->where('environment_id', $environment?->id))
            ->where('status', ErrorIssue::STATUS_OPEN)
            ->where('last_seen_at', '>=', now()->subHours(self::SUMMARY_HOURS))
            ->count();
    }

    /**
     * The same count for many environments at once.
     *
     * @param  array<int>  $environmentIds
     * @return array<int, int> by environment id, with a zero for each one without errors
     */
    public function activeIssueCounts(array $environmentIds): array
    {
        $counts = array_fill_keys($environmentIds, 0);
        if (! config()->boolean('lifna.error_tracking.enabled')) {
            return $counts;
        }
        ErrorIssue::query()->whereIn('environment_id', $environmentIds)->where('status', ErrorIssue::STATUS_OPEN)
            ->where('last_seen_at', '>=', now()->subHours(self::SUMMARY_HOURS))->get(['environment_id'])
            ->each(function (ErrorIssue $issue) use (&$counts): void {
                $counts[$issue->environment_id]++;
            });

        return $counts;
    }

    /** @return Collection<int, ErrorIssue> */
    public function latestIssues(Environment $env, int $limit = 5): Collection
    {
        if (! config()->boolean('lifna.error_tracking.enabled')) {
            return collect();
        }

        return $env->errorIssues()
            ->where('status', ErrorIssue::STATUS_OPEN)
            ->orderByDesc('last_seen_at')
            ->limit($limit)
            ->get();
    }
}
