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
     */
    public function syncRecentDays(Site $site): void
    {
        if (! $site->hasBunnyCdn() || ! $this->bunnyCdn->configured()) {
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

            try {
                $counts = $this->bunnyCdn->dailyVisitors($site, $date);
            } catch (\Throwable $e) {
                Log::info('Bunny visitor log sync failed', ['site' => $site->slug, 'date' => $date->toDateString(), 'error' => $e->getMessage()]);

                continue;
            }

            SiteVisitorDay::updateOrCreate(
                ['site_id' => $site->id, 'date' => $date->toDateString()],
                [...$counts, 'synced_at' => now()],
            );
        }
    }

    /**
     * Counts visitors, page views, requests and bandwidth from the production container's own
     * web server log, for sites with no CDN in front of them. Runners keep the same three days
     * of logs Bunny does, so the days are re-read on the same schedule.
     */
    public function syncOriginDays(Site $site): void
    {
        $env = $site->productionEnvironment()->first();
        if (! $env instanceof Environment || blank($env->server_path)) {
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
