<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Server;
use App\Models\ServerUsageSample;
use Illuminate\Support\Carbon;

/**
 * Keeps a history of each Pod's CPU, memory and disk use from its heartbeats and reads it back
 * as the numbers resize decisions need.
 */
class ServerUsageService
{
    // Heartbeats come every 30 seconds; one sample in five minutes is plenty to see a trend.
    public const SAMPLE_MINUTES = 5;

    // Fewer samples than this (a couple of hours' worth) isn't enough to resize on.
    public const MIN_SAMPLES = 24;

    /** @param  array<string, mixed>  $capacity */
    public function record(Server $server, array $capacity): ?ServerUsageSample
    {
        $latest = $server->usageSamples()->latest('recorded_at')->first();
        if ($latest instanceof ServerUsageSample && $latest->recorded_at->gt(now()->subMinutes(self::SAMPLE_MINUTES))) {
            return null;
        }

        $cores = is_numeric($capacity['cpu_cores'] ?? null) ? max(1, (int) $capacity['cpu_cores']) : 1;
        $load = is_numeric($capacity['load_1m'] ?? null) ? max(0.0, (float) $capacity['load_1m']) : 0.0;

        return $server->usageSamples()->create([
            'recorded_at' => now(),
            'cpu_cores' => $cores,
            'load_1m' => round($load, 2),
            'cpu_percent' => (int) min(100, round($load / $cores * 100)),
            'memory_percent' => $this->percent($capacity, 'memory'),
            'disk_percent' => $this->percent($capacity, 'disk'),
        ]);
    }

    /**
     * Average and 95th percentile use over the last hours, or null without enough samples.
     *
     * @return array{samples: int, cpu_avg: int, cpu_p95: int, memory_avg: int, memory_p95: int, disk_max: int}|null
     */
    public function summary(Server $server, int $hours = 24): ?array
    {
        $samples = $server->usageSamples()->where('recorded_at', '>=', now()->subHours($hours))->get();
        if ($samples->count() < self::MIN_SAMPLES) {
            return null;
        }

        return [
            'samples' => $samples->count(),
            'cpu_avg' => $this->average($cpu = array_values($samples->map(fn (ServerUsageSample $s): int => $s->cpu_percent)->all())),
            'cpu_p95' => $this->p95($cpu),
            'memory_avg' => $this->average($memory = array_values($samples->map(fn (ServerUsageSample $s): int => $s->memory_percent)->all())),
            'memory_p95' => $this->p95($memory),
            'disk_max' => max([0, ...$samples->map(fn (ServerUsageSample $s): int => $s->disk_percent)->all()]),
        ];
    }

    // Each range is averaged into buckets so a month of five-minute samples stays a readable line.
    public const array RANGES = [
        '24h' => ['hours' => 24, 'bucket_minutes' => 10, 'label' => '24 hours'],
        '7d' => ['hours' => 168, 'bucket_minutes' => 60, 'label' => '7 days'],
        '30d' => ['hours' => 720, 'bucket_minutes' => 360, 'label' => '30 days'],
    ];

    /**
     * Average CPU, memory and disk use per bucket over a range, oldest first. A bucket with no samples
     * stays null, so a Pod that stopped reporting shows as a gap rather than a flat line.
     *
     * @return list<array{date: string, cpu: int|null, memory: int|null, disk: int|null, load: float|null, cpu_max: int|null, memory_max: int|null}>
     */
    public function history(Server $server, string $range = '24h'): array
    {
        [$start, $end, $bucket] = $this->buckets($range);

        $grouped = $server->usageSamples()
            ->where('recorded_at', '>=', Carbon::createFromTimestamp($start))
            ->orderBy('recorded_at')
            ->get()
            ->groupBy(fn (ServerUsageSample $sample): int => intdiv($sample->recorded_at->getTimestamp(), $bucket) * $bucket);

        $points = [];
        for ($at = $start; $at <= $end; $at += $bucket) {
            $samples = $grouped->get($at);
            if ($samples === null) {
                $points[] = ['date' => Carbon::createFromTimestamp($at)->toIso8601String(), 'cpu' => null, 'memory' => null, 'disk' => null, 'load' => null, 'cpu_max' => null, 'memory_max' => null];

                continue;
            }
            $cpu = array_values($samples->map(fn (ServerUsageSample $s): int => $s->cpu_percent)->all());
            $memory = array_values($samples->map(fn (ServerUsageSample $s): int => $s->memory_percent)->all());
            $points[] = [
                'date' => Carbon::createFromTimestamp($at)->toIso8601String(),
                'cpu' => $this->average($cpu),
                'memory' => $this->average($memory),
                // Disk only grows between clean-ups, so the bucket's highest reading is the honest one.
                'disk' => max([0, ...$samples->map(fn (ServerUsageSample $s): int => $s->disk_percent)->all()]),
                'load' => round((float) $samples->map(fn (ServerUsageSample $s): float => $s->load_1m)->avg(), 2),
                // Averaging hides short spikes, so the true peak travels alongside for the headline figure.
                'cpu_max' => max([0, ...$cpu]),
                'memory_max' => max([0, ...$memory]),
            ];
        }

        return $points;
    }

    /**
     * The first and last bucket of a range and the seconds each covers, so other graphs can share its time axis.
     *
     * @return array{int, int, int}
     */
    public function buckets(string $range): array
    {
        $window = self::RANGES[$range] ?? self::RANGES['24h'];
        $bucket = $window['bucket_minutes'] * 60;
        $end = intdiv(now()->getTimestamp(), $bucket) * $bucket;

        return [$end - $window['hours'] * 3600 + $bucket, $end, $bucket];
    }

    /** Why the server needs more room, or null when a day of use fits the current size. */
    public function pressure(Server $server): ?string
    {
        $summary = $this->summary($server);
        if ($summary === null) {
            return null;
        }
        if ($summary['memory_p95'] >= config()->integer('lifna.autoscale.memory_percent')) {
            return "memory use reached {$summary['memory_p95']}% for much of the last day";
        }
        if ($summary['cpu_p95'] >= config()->integer('lifna.autoscale.cpu_percent')) {
            return "CPU use reached {$summary['cpu_p95']}% for much of the last day";
        }

        return null;
    }

    /** @param  array<string, mixed>  $capacity */
    private function percent(array $capacity, string $resource): int
    {
        $total = $capacity[$resource . '_bytes'] ?? null;
        $used = $capacity[$resource . '_used_bytes'] ?? null;
        if (! is_numeric($total) || ! is_numeric($used) || (float) $total <= 0) {
            return 0;
        }

        return (int) round(min(100, max(0, (float) $used / (float) $total * 100)));
    }

    /** @param  list<int>  $values */
    private function average(array $values): int
    {
        return $values === [] ? 0 : (int) round(array_sum($values) / count($values));
    }

    /** @param  list<int>  $values */
    private function p95(array $values): int
    {
        if ($values === []) {
            return 0;
        }
        sort($values);

        return $values[(int) max(0, ceil(count($values) * 0.95) - 1)];
    }
}
