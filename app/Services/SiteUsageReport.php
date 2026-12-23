<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use App\Models\UsageRecord;
use App\Models\UsageSnapshot;
use App\Services\Demo\DemoMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * What one site consumed over a date range. Traffic comes from the daily counts in
 * site_visitor_days, so range totals and this-month totals add up from the same rows.
 * A day nobody counted stays null: missing data is never shown as zero.
 *
 * @phpstan-type TrafficDay array{date: string, visitors: int|null, page_views: int|null, bandwidth_bytes: int|null}
 * @phpstan-type DeployDay array{date: string, success: int, failed: int}
 */
class SiteUsageReport
{
    public const array RANGES = [7, 30, 60, 90];

    // Usage is measured hourly; a few missed runs are normal, a whole morning of them is not.
    private const int STOPPED_AFTER_HOURS = 6;

    public function __construct(private readonly BunnyCdnService $bunnyCdn) {}

    public static function range(mixed $days): int
    {
        $days = is_numeric($days) ? (int) $days : 30;

        return in_array($days, self::RANGES, true) ? $days : 30;
    }

    /**
     * @return array{
     *     days: int,
     *     from: CarbonImmutable,
     *     to: CarbonImmutable,
     *     traffic: array{series: list<TrafficDay>, measured_days: int, visitors: int|null, page_views: int|null, bandwidth_bytes: int|null, month_visitors: int|null, month_page_views: int|null, peak: TrafficDay|null, source: string},
     *     storage: array{series: list<array{date: string, db_bytes: int, files_bytes: int}>, db_bytes: int|null, files_bytes: int|null, total_bytes: int|null, measured_at: CarbonImmutable|null},
     *     deployments: array{series: list<DeployDay>, total: int, success: int, failed: int, other: int, success_rate: int|null, average_seconds: int|null},
     *     server: Server|null,
     *     problem: array{state: string, title: string, message: string}|null,
     * }
     */
    public function build(Site $site, int $days): array
    {
        $days = self::range($days);
        $to = CarbonImmutable::now()->startOfDay();
        $from = $to->subDays($days - 1);
        $dates = [];
        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $dates[] = $date->format('Y-m-d');
        }

        return [
            'days' => $days,
            'from' => $from,
            'to' => $to,
            'traffic' => $this->traffic($site, $dates, $from, $to),
            'storage' => $this->storage($site, $dates, $from),
            'deployments' => $this->deployments($site, $dates, $from),
            'server' => $this->server($site),
            'problem' => $this->problem($site),
        ];
    }

    /**
     * Why the figures are missing or out of date, so a gap is never mistaken for a quiet site.
     *
     * @return array{state: string, title: string, message: string}|null
     */
    private function problem(Site $site): ?array
    {
        $production = $site->productionEnvironment()->first();
        // A demo measures nothing, and before Production is live there is nothing to measure.
        if (DemoMode::enabled() || ! $production instanceof Environment || ! $production->hasGoneLive()) {
            return null;
        }

        if ($site->hasBunnyCdn() && ! $this->bunnyCdn->configured()) {
            return [
                'state' => 'cdn-not-connected',
                'title' => 'Traffic is not being counted',
                'message' => "Visitors reach {$site->name} through Bunny CDN, but Lifna is not connected to Bunny, so it cannot count visitors or bandwidth. Missing figures here do not mean zero.",
            ];
        }

        $staleBefore = now()->subHours(self::STOPPED_AFTER_HOURS);
        $measuredAt = UsageRecord::where('site_id', $site->id)->max('recorded_at');
        if (! is_string($measuredAt)) {
            return [
                'state' => 'not-started',
                'title' => 'Usage has not been measured yet',
                'message' => 'Lifna measures every site once an hour, but has no measurement for this one yet. Missing figures here do not mean zero.',
            ];
        }
        if (Carbon::parse($measuredAt)->lt($staleBefore)) {
            return [
                'state' => 'stopped',
                'title' => 'Usage measurement has stopped',
                'message' => 'Last measured on ' . Carbon::parse($measuredAt)->format('j M Y \\a\\t H:i') . ' UTC. Lifna normally measures every hour, so anything since then is missing, not zero.',
            ];
        }

        $countedAt = SiteVisitorDay::where('site_id', $site->id)->max('synced_at');
        if ($site->hasBunnyCdn() && (! is_string($countedAt) || Carbon::parse($countedAt)->lt($staleBefore))) {
            return [
                'state' => 'cdn-failing',
                'title' => 'Traffic is not being counted',
                'message' => 'Lifna could not read this site\'s traffic from Bunny CDN. '
                    . (is_string($countedAt) ? 'Visitors were last counted on ' . Carbon::parse($countedAt)->format('j M Y \\a\\t H:i') . ' UTC. ' : '')
                    . 'Missing figures here do not mean zero.',
            ];
        }

        return null;
    }

    /**
     * @param  list<string>  $dates
     * @return array{series: list<TrafficDay>, measured_days: int, visitors: int|null, page_views: int|null, bandwidth_bytes: int|null, month_visitors: int|null, month_page_views: int|null, peak: TrafficDay|null, source: string}
     */
    private function traffic(Site $site, array $dates, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $monthStart = $to->startOfMonth();
        $earliest = $from->lt($monthStart) ? $from : $monthStart;
        $counted = SiteVisitorDay::where('site_id', $site->id)
            ->whereDate('date', '>=', $earliest->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->get(['date', 'unique_visitors', 'page_views', 'bandwidth_bytes'])
            ->keyBy(fn (SiteVisitorDay $day): string => $day->date->format('Y-m-d'));

        // Bunny's daily log counts carry visitors and page views only; its bandwidth arrives as
        // a running monthly total on the usage snapshots, so each day is the step from the day before.
        $cdnBandwidth = $site->hasBunnyCdn() ? $this->cdnDailyBandwidth($site, $from, $to) : [];

        $series = [];
        $peak = null;
        foreach ($dates as $date) {
            $day = $counted->get($date);
            $bandwidth = $day instanceof SiteVisitorDay && (int) $day->bandwidth_bytes > 0
                ? (int) $day->bandwidth_bytes
                : ($cdnBandwidth[$date] ?? ($day instanceof SiteVisitorDay && ! $site->hasBunnyCdn() ? 0 : null));
            $row = [
                'date' => $date,
                'visitors' => $day instanceof SiteVisitorDay ? (int) $day->unique_visitors : null,
                'page_views' => $day instanceof SiteVisitorDay ? (int) $day->page_views : null,
                'bandwidth_bytes' => $bandwidth,
            ];
            $series[] = $row;
            if ($row['visitors'] !== null && ($peak === null || $row['visitors'] > $peak['visitors'])) {
                $peak = $row;
            }
        }

        $measured = array_values(array_filter($series, fn (array $row): bool => $row['visitors'] !== null));
        $withBandwidth = array_filter($series, fn (array $row): bool => $row['bandwidth_bytes'] !== null);
        $month = $counted->filter(fn (SiteVisitorDay $day): bool => $day->date->gte($monthStart));

        return [
            'series' => $series,
            'measured_days' => count($measured),
            'visitors' => $measured === [] ? null : array_sum(array_column($measured, 'visitors')),
            'page_views' => $measured === [] ? null : array_sum(array_column($measured, 'page_views')),
            'bandwidth_bytes' => $withBandwidth === [] ? null : array_sum(array_column($withBandwidth, 'bandwidth_bytes')),
            'month_visitors' => $month->isEmpty() ? null : $this->wholeNumber($month->sum('unique_visitors')),
            'month_page_views' => $month->isEmpty() ? null : $this->wholeNumber($month->sum('page_views')),
            'peak' => $peak,
            'source' => $site->hasBunnyCdn() ? 'Counted daily from Bunny CDN logs.' : "Counted daily from the production web server's log.",
        ];
    }

    /** @return array<string, int> */
    private function cdnDailyBandwidth(Site $site, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $snapshots = UsageSnapshot::where('site_id', $site->id)
            ->where('recorded_at', '>=', $from->subDay())
            ->where('recorded_at', '<', $to->addDay())
            ->orderBy('recorded_at')
            // A snapshot with no requests at all was taken while Bunny could not be read.
            ->where(fn ($query) => $query->where('bandwidth_bytes', '>', 0)->orWhere('visits', '>', 0))
            ->get(['recorded_at', 'bandwidth_bytes']);

        $daily = [];
        $previous = null;
        foreach ($snapshots as $snapshot) {
            $date = Carbon::parse($snapshot->recorded_at)->format('Y-m-d');
            $sameMonth = $previous instanceof UsageSnapshot && Carbon::parse($previous->recorded_at)->format('Y-m') === Carbon::parse($snapshot->recorded_at)->format('Y-m');
            $daily[$date] = $sameMonth
                ? max(0, (int) $snapshot->bandwidth_bytes - (int) $previous->bandwidth_bytes)
                : (int) $snapshot->bandwidth_bytes;
            $previous = $snapshot;
        }

        return $daily;
    }

    /**
     * @param  list<string>  $dates
     * @return array{series: list<array{date: string, db_bytes: int, files_bytes: int}>, db_bytes: int|null, files_bytes: int|null, total_bytes: int|null, measured_at: CarbonImmutable|null}
     */
    private function storage(Site $site, array $dates, CarbonImmutable $from): array
    {
        $snapshots = UsageSnapshot::where('site_id', $site->id)
            ->where('recorded_at', '>=', $from)
            // A Drupal site is never 0 bytes: such a snapshot means the size could not be read.
            ->where(fn ($query) => $query->where('db_size_bytes', '>', 0)->orWhere('files_size_bytes', '>', 0))
            ->orderBy('recorded_at')
            ->get(['recorded_at', 'db_size_bytes', 'files_size_bytes'])
            ->keyBy(fn (UsageSnapshot $snapshot): string => Carbon::parse($snapshot->recorded_at)->format('Y-m-d'));

        $series = [];
        foreach ($dates as $date) {
            $snapshot = $snapshots->get($date);
            if ($snapshot instanceof UsageSnapshot) {
                $series[] = ['date' => $date, 'db_bytes' => (int) $snapshot->db_size_bytes, 'files_bytes' => (int) $snapshot->files_size_bytes];
            }
        }

        $latest = $snapshots->last();
        if (! $latest instanceof UsageSnapshot) {
            return ['series' => $series, 'db_bytes' => null, 'files_bytes' => null, 'total_bytes' => null, 'measured_at' => null];
        }

        return [
            'series' => $series,
            'db_bytes' => (int) $latest->db_size_bytes,
            'files_bytes' => (int) $latest->files_size_bytes,
            'total_bytes' => (int) $latest->db_size_bytes + (int) $latest->files_size_bytes,
            'measured_at' => CarbonImmutable::parse($latest->recorded_at),
        ];
    }

    /**
     * Every deployment attempt on every environment counts, failed ones included; queued and
     * cancelled ones count towards the total but not the success rate.
     *
     * @param  list<string>  $dates
     * @return array{series: list<DeployDay>, total: int, success: int, failed: int, other: int, success_rate: int|null, average_seconds: int|null}
     */
    private function deployments(Site $site, array $dates, CarbonImmutable $from): array
    {
        $deployments = Deployment::where('site_id', $site->id)
            ->where('created_at', '>=', $from)
            ->get(['status', 'created_at', 'duration_seconds']);

        $byDay = array_fill_keys($dates, ['success' => 0, 'failed' => 0]);
        foreach ($deployments as $deployment) {
            $date = $deployment->created_at?->format('Y-m-d');
            if ($date === null) {
                continue;
            }
            if (! isset($byDay[$date])) {
                continue;
            }
            if ($deployment->status === 'success') {
                $byDay[$date]['success']++;
            } elseif ($deployment->status === 'failed') {
                $byDay[$date]['failed']++;
            }
        }

        $success = $deployments->where('status', 'success');
        $failed = $deployments->where('status', 'failed')->count();
        $finished = $success->count() + $failed;
        $durations = $success->pluck('duration_seconds')->filter(fn (mixed $seconds): bool => is_numeric($seconds) && (int) $seconds > 0);

        return [
            'series' => array_map(fn (string $date): array => ['date' => $date, ...$byDay[$date]], $dates),
            'total' => $deployments->count(),
            'success' => $success->count(),
            'failed' => $failed,
            'other' => $deployments->count() - $finished,
            'success_rate' => $finished > 0 ? (int) round($success->count() / $finished * 100) : null,
            'average_seconds' => $durations->isEmpty() ? null : (int) round((float) $durations->avg()),
        ];
    }

    private function server(Site $site): ?Server
    {
        $server = $site->server;
        if ($server instanceof Server) {
            return $server;
        }

        $production = $site->productionEnvironment()->with('server')->first();

        return $production instanceof Environment && $production->server instanceof Server ? $production->server : null;
    }

    private function wholeNumber(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
