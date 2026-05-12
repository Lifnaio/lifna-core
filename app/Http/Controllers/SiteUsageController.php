<?php

namespace App\Http\Controllers;

use App\Models\Action;
use App\Models\Site;
use App\Models\UsageSnapshot;
use Illuminate\Http\Request;

/**
 * Site usage page — time-series storage growth + deploy frequency + a header
 * stat row. Reads from usage_snapshots (one row per site per day) and Actions.
 */
class SiteUsageController extends Controller
{
    public function show(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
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
            ->get(['recorded_at', 'db_size_bytes', 'files_size_bytes', 'solr_size_bytes', 'visits', 'bandwidth_bytes']);

        $storageSeries = $snapshots->map(fn ($s) => [
            'date' => $s->recorded_at->format('Y-m-d'),
            'db_mb' => round($s->db_size_bytes / 1024 / 1024, 2),
            'files_mb' => round($s->files_size_bytes / 1024 / 1024, 2),
            'solr_mb' => round($s->solr_size_bytes / 1024 / 1024, 2),
        ])->values();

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

        return view('sites.usage', [
            'site' => $site,
            'days' => $days,
            'storageSeries' => $storageSeries,
            'deploySeries' => $deploySeries,
            'stats' => [
                'deploys_successful' => $deploysSuccessful,
                'deploys_failed' => $deploysFailed,
                'success_rate' => $successRate,
                'avg_deploy_duration_seconds' => $avgDeployDurationSeconds,
                'current_storage_mb' => $currentStorageMb,
            ],
        ]);
    }
}
