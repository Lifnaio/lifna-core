<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

class VisitorCountService
{
    // Bunny keeps raw logs for 3 days: today plus the two before it.
    private const int LOG_RETENTION_DAYS = 3;

    private const string ORIGIN_COUNTER = '/usr/local/share/lifna/traffic/count.php';

    public function __construct(
        private readonly BunnyCdnService $bunnyCdn,
        private readonly SiteProvisioningService $provisioner,
    ) {}

    /**
     * Pull visitor counts for every day Bunny still has logs for. A day is
     * re-read until a sync lands after it has fully ended (plus a margin for
     * Bunny's log delivery delay), after which it's treated as final.
     *
     * @return string|null why a day could not be counted, or null when every day was
     */
    public function syncRecentDays(Site $site): ?string
    {
        if (! $site->hasBunnyCdn() || ! $this->bunnyCdn->configured()) {
            return null;
        }

        $error = null;
        $loggingChecked = false;

        $today = now()->utc()->startOfDay();

        for ($offset = self::LOG_RETENTION_DAYS - 1; $offset >= 0; $offset--) {
            $date = $today->copy()->subDays($offset);

            $existing = SiteVisitorDay::where('site_id', $site->id)
                ->whereDate('date', $date->toDateString())
                ->first();
            if ($this->isFinal($existing, $date)) {
                continue;
            }

            try {
                $counts = $this->bunnyCdn->dailyVisitors($site, $date);
                if ($counts['page_views'] === 0 && ! $loggingChecked) {
                    if (! $this->bunnyCdn->loggingEnabled($site)) {
                        return 'Visitors cannot be counted: logging is turned off on the Bunny pull zone.';
                    }
                    $loggingChecked = true;
                }
            } catch (\Throwable $e) {
                $error = 'Visitors could not be counted: ' . $e->getMessage();
                Log::info('Bunny visitor log sync failed', ['site' => $site->slug, 'date' => $date->toDateString(), 'error' => $e->getMessage()]);

                continue;
            }

            SiteVisitorDay::updateOrCreate(
                ['site_id' => $site->id, 'date' => $date->toDateString()],
                [...$counts, 'synced_at' => now()],
            );
        }

        return $error;
    }

    /**
     * Counts visitors, page views, requests and bandwidth from the production container's own
     * web server log, for sites with no CDN in front of them. Runners keep the same three days
     * of logs Bunny does, so the days are re-read on the same schedule.
     */
    public function syncOriginDays(Site $site): void
    {
        $env = $site->productionEnvironment()->first();
        // Before Production has gone live the only requests are the setup page's, not the site's traffic.
        if (! $env instanceof Environment || blank($env->server_path) || ! $env->hasGoneLive()) {
            return;
        }

        $today = now()->utc()->startOfDay();

        for ($offset = self::LOG_RETENTION_DAYS - 1; $offset >= 0; $offset--) {
            $date = $today->copy()->subDays($offset);

            $existing = SiteVisitorDay::where('site_id', $site->id)
                ->whereDate('date', $date->toDateString())
                ->first();
            if ($this->isFinal($existing, $date)) {
                continue;
            }

            $run = $this->provisioner->runUsageCommand($env, ['php', self::ORIGIN_COUNTER, $date->toDateString()]);
            $counts = $run['success'] ? json_decode(trim($run['output']), true) : null;
            if (! is_array($counts)) {
                // Containers on a runner image from before the traffic log can't count; the
                // other days would fail the same way.
                Log::info('Origin traffic count failed', ['site' => $site->slug, 'date' => $date->toDateString(), 'output' => mb_substr($run['output'], 0, 500)]);

                return;
            }

            SiteVisitorDay::updateOrCreate(
                ['site_id' => $site->id, 'date' => $date->toDateString()],
                [
                    'unique_visitors' => $this->countOf($counts, 'unique_visitors'),
                    'page_views' => $this->countOf($counts, 'page_views'),
                    'requests' => $this->countOf($counts, 'requests'),
                    'bandwidth_bytes' => $this->countOf($counts, 'bandwidth_bytes'),
                    'synced_at' => now(),
                ],
            );
        }
    }

    /**
     * Page views and bandwidth this calendar month from the daily counts. Null when no day of
     * the month has been counted yet.
     *
     * @return array{page_views: int, bandwidth_bytes: int}|null
     */
    public function monthlyTraffic(Site $site): ?array
    {
        $days = SiteVisitorDay::where('site_id', $site->id)
            ->whereDate('date', '>=', now()->utc()->startOfMonth()->toDateString())
            ->whereDate('date', '<=', now()->utc()->toDateString());

        if (! $days->exists()) {
            return null;
        }

        return [
            'page_views' => (int) $days->clone()->sum('page_views'),
            'bandwidth_bytes' => (int) $days->clone()->sum('bandwidth_bytes'),
        ];
    }

    /**
     * This month's traffic for many sites from the same daily counts the site usage page adds up, so the
     * workspace and the site always agree. A site with no counted day is left out: that is not zero.
     *
     * @param  list<int>  $siteIds
     * @return array<int, array{visitors: int, page_views: int, measured_days: int}>
     */
    public function monthToDate(array $siteIds): array
    {
        $totals = [];
        SiteVisitorDay::query()
            ->whereIn('site_id', $siteIds)
            ->whereDate('date', '>=', now()->startOfMonth()->toDateString())
            ->whereDate('date', '<=', now()->toDateString())
            ->get(['site_id', 'unique_visitors', 'page_views'])
            ->groupBy('site_id')
            ->each(function (\Illuminate\Support\Collection $days, int|string $siteId) use (&$totals): void {
                $totals[(int) $siteId] = [
                    'visitors' => $this->total($days, 'unique_visitors'),
                    'page_views' => $this->total($days, 'page_views'),
                    'measured_days' => $days->count(),
                ];
            });

        return $totals;
    }

    /** @param \Illuminate\Support\Collection<int, SiteVisitorDay> $days */
    private function total(\Illuminate\Support\Collection $days, string $column): int
    {
        $sum = $days->sum($column);

        return is_numeric($sum) ? (int) $sum : 0;
    }

    /** @param array<mixed> $counts */
    private function countOf(array $counts, string $key): int
    {
        return is_numeric($counts[$key] ?? null) ? max(0, (int) $counts[$key]) : 0;
    }

    /** A day is final once a sync lands after it has fully ended, plus a margin for log delivery. */
    private function isFinal(?SiteVisitorDay $day, CarbonInterface $date): bool
    {
        return (bool) $day?->synced_at?->gt($date->copy()->endOfDay()->addHours(2));
    }

    /**
     * Visitors this calendar month: daily unique visitors summed. Null when no
     * day of the month has been counted yet, so callers can tell "no data"
     * apart from "no visitors".
     */
    public function monthlyVisitors(Site $site): ?int
    {
        $days = SiteVisitorDay::where('site_id', $site->id)
            ->whereDate('date', '>=', now()->utc()->startOfMonth()->toDateString())
            ->whereDate('date', '<=', now()->utc()->toDateString());

        if (! $days->exists()) {
            return null;
        }

        return (int) $days->sum('unique_visitors');
    }
}
