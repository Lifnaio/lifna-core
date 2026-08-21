<?php

namespace App\Http\Controllers;

use App\Models\Action;
use App\Models\Site;
use App\Models\UsageSnapshot;
use App\Services\BillingService;
use Illuminate\Http\Request;

/**
 * Site usage page — time-series storage growth, traffic, CDN cache health,
 * deploy frequency, and a header stat row. Reads from usage_snapshots and Actions.
 */
class SiteUsageController extends Controller
{
    public function __construct(private readonly BillingService $billing) {}

    public function show(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->with('currentUsage')->firstOrFail();
        $this->authorize('view', $site);

        $days = (int) $request->input('days', 30);
        if (! in_array($days, [7, 30, 60, 90], true)) {
            $days = 30;
        }

        $since = now()->subDays($days)->startOfDay();

        // Storage snapshots — daily, normalised to MB for chart readability.
        $snapshots = UsageSnapshot::where('site_id', $site->id)
            ->where('recorded_at', '>=', $since)
            ->orderBy('recorded_at')
            ->get(['recorded_at', 'db_size_bytes', 'files_size_bytes', 'visits', 'bandwidth_bytes', 'cache_hit_ratio']);

        $previousSnapshot = UsageSnapshot::where('site_id', $site->id)
            ->where('recorded_at', '<', $since)
            ->orderByDesc('recorded_at')
            ->first(['recorded_at', 'visits']);

        $storageSeries = $snapshots->map(fn ($s): array => [
            'date' => $s->recorded_at->format('Y-m-d'),
            'db_mb' => round($s->db_size_bytes / 1024 / 1024, 2),
            'files_mb' => round($s->files_size_bytes / 1024 / 1024, 2),
        ])->values();

        $visitorSeries = [];
        $previous = $previousSnapshot;
        foreach ($snapshots as $snapshot) {
            $sameMonth = $previous && $previous->recorded_at->format('Y-m') === $snapshot->recorded_at->format('Y-m');
            $dailyVisits = $sameMonth
                ? max(0, (int) $snapshot->visits - (int) $previous->visits)
                : (int) $snapshot->visits;

            $visitorSeries[] = [
                'date' => $snapshot->recorded_at->format('Y-m-d'),
                'visits' => $dailyVisits,
                'month_total' => (int) $snapshot->visits,
                'bandwidth_mb' => round($snapshot->bandwidth_bytes / 1024 / 1024, 2),
            ];
            $previous = $snapshot;
        }
        $visitorSeries = collect($visitorSeries);

        $cacheHitSeries = [];
        $latestCacheHitRatio = null;
        foreach ($snapshots as $snapshot) {
            if ($snapshot->cache_hit_ratio === null) {
                continue;
            }

            $recordedAt = $snapshot->recorded_at instanceof \Carbon\CarbonInterface
                ? $snapshot->recorded_at
                : \Carbon\CarbonImmutable::parse((string) $snapshot->recorded_at);
            $ratio = round((float) $snapshot->cache_hit_ratio, 2);
            $cacheHitSeries[] = [
                'date' => $recordedAt->format('Y-m-d'),
                'ratio' => $ratio,
            ];
            $latestCacheHitRatio = $ratio;
        }

        // Deploy frequency — count successful + failed deploy actions per day.
        // Bucketed in PHP rather than SQL because date functions diverge across
        // sqlite/mysql and the volume is small (~30 rows/day max).
        $deploys = Action::where('site_id', $site->id)
            ->where('type', 'deploy')
            ->where('created_at', '>=', $since)
            ->get(['status', 'created_at']);

        $deploysByDay = [];
        foreach (range(0, $days - 1) as $offset) {
            $date = now()->subDays($days - 1 - $offset)->format('Y-m-d');
            $deploysByDay[$date] = ['date' => $date, 'success' => 0, 'failed' => 0];
        }
        foreach ($deploys as $d) {
            $key = $d->created_at->format('Y-m-d');
            if (! isset($deploysByDay[$key])) {
                continue;
            }
            if ($d->status === 'success') {
                $deploysByDay[$key]['success']++;
            } elseif ($d->status === 'failed') {
                $deploysByDay[$key]['failed']++;
            }
        }
        $deploySeries = array_values($deploysByDay);

        // Header stat row — at-a-glance numbers for the period.
        $deployCount = $deploys->count();
        $deploysSuccessful = $deploys->where('status', 'success')->count();
        $deploysFailed = $deploys->where('status', 'failed')->count();
        $successRate = $deployCount > 0 ? round(($deploysSuccessful / $deployCount) * 100) : null;

        $avgDeployDurationSeconds = (int) round(
            Action::where('site_id', $site->id)
                ->where('type', 'deploy')
                ->where('status', 'success')
                ->where('created_at', '>=', $since)
                ->whereNotNull('duration_seconds')
                ->avg('duration_seconds') ?? 0,
        );

        $latestSnapshot = $snapshots->last();
        $currentStorageMb = $latestSnapshot
            ? round(($latestSnapshot->db_size_bytes + $latestSnapshot->files_size_bytes) / 1024 / 1024, 1)
            : 0.0;
        $currentVisits = (int) ($site->currentUsage?->visits ?? $latestSnapshot?->visits ?? 0);
        $currentBandwidthMb = round(($site->currentUsage?->bandwidth_bytes ?? $latestSnapshot?->bandwidth_bytes ?? 0) / 1024 / 1024, 1);
        $periodVisits = (int) $visitorSeries->sum('visits');
        $peakVisitorDay = $visitorSeries
            ->sortByDesc('visits')
            ->first();

        return view('sites.usage', [
            'site' => $site,
            'days' => $days,
            'storageSeries' => $storageSeries,
            'visitorSeries' => $visitorSeries->values(),
            'cacheHitSeries' => $cacheHitSeries,
            'deploySeries' => $deploySeries,
            'cdnBillingEstimate' => $this->billing->getCdnBillingEstimate($site),
            'stats' => [
                'current_visits' => $currentVisits,
                'period_visits' => $periodVisits,
                'current_bandwidth_mb' => $currentBandwidthMb,
                'latest_cache_hit_ratio' => $latestCacheHitRatio,
                'peak_visitor_day' => $peakVisitorDay,
                'deploys_successful' => $deploysSuccessful,
                'deploys_failed' => $deploysFailed,
                'success_rate' => $successRate,
                'avg_deploy_duration_seconds' => $avgDeployDurationSeconds,
                'current_storage_mb' => $currentStorageMb,
            ],
        ]);
    }
}
