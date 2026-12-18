<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * Radar is a site's monitoring home: errors, response times and logs for every environment on one page.
 */
class RadarService
{
    private const int SUMMARY_HOURS = 24;

    public function __construct(private readonly PerformanceService $performance) {}

    public function enabled(): bool
    {
        if (config()->boolean('lifna.error_tracking.enabled')) {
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
     * @return list<array{env: Environment, open_issues: int, new_issues: int, requests: int, p95_ms: ?int, error_rate: ?float}>
     */
    public function overview(Site $site): array
    {
        $environments = $this->environments($site);
        $dayAgo = now()->subHours(self::SUMMARY_HOURS);
        $trackErrors = config()->boolean('lifna.error_tracking.enabled');
        $trackPerformance = $this->performance->enabled();

        $issueCounts = $trackErrors
            ? ErrorIssue::query()
                ->whereIn('environment_id', $environments->pluck('id'))
                ->where('status', ErrorIssue::STATUS_OPEN)
                ->toBase()
                ->selectRaw('environment_id, count(*) as open_total, sum(case when first_seen_at >= ? then 1 else 0 end) as new_total', [$dayAgo])
                ->groupBy('environment_id')
                ->get()
                ->keyBy('environment_id')
            : collect();

        return array_values($environments->map(function (Environment $env) use ($issueCounts, $trackPerformance): array {
            $counts = $issueCounts->get($env->id);
            $summary = $trackPerformance ? $this->performance->summary($env, self::SUMMARY_HOURS) : null;

            return [
                'env' => $env,
                'open_issues' => (int) ($counts->open_total ?? 0),
                'new_issues' => (int) ($counts->new_total ?? 0),
                'requests' => $summary['requests'] ?? 0,
                'p95_ms' => $summary['p95_ms'] ?? null,
                'error_rate' => $summary['error_rate'] ?? null,
            ];
        })->all());
    }

    /**
     * Open issues seen in the last day across the site, for the sidebar badge.
     */
    public function activeIssueCount(Site $site): int
    {
        if (! config()->boolean('lifna.error_tracking.enabled')) {
            return 0;
        }

        return ErrorIssue::query()
            ->whereHas('environment', fn ($query) => $query->where('site_id', $site->id)->where('type', '!=', 'update'))
            ->where('status', ErrorIssue::STATUS_OPEN)
            ->where('last_seen_at', '>=', now()->subHours(self::SUMMARY_HOURS))
            ->count();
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
