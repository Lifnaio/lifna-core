<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Site;
use App\Models\SiteVisitorDay;
use Illuminate\Support\Facades\Log;

class VisitorCountService
{
    // Bunny keeps raw logs for 3 days: today plus the two before it.
    private const int LOG_RETENTION_DAYS = 3;

    public function __construct(private readonly BunnyCdnService $bunnyCdn) {}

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
            if ($existing?->synced_at && $existing->synced_at->gt($date->copy()->endOfDay()->addHours(2))) {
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
