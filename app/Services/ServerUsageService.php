<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Server;
use App\Models\ServerUsageSample;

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
        $latest = $server->usageSamples()->max('recorded_at');
        if ($latest !== null && now()->subMinutes(self::SAMPLE_MINUTES)->lt($latest)) {
            return null;
        }

        $cores = max(1, (int) ($capacity['cpu_cores'] ?? 1));
        $load = max(0.0, (float) ($capacity['load_1m'] ?? 0));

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
            'cpu_avg' => (int) round((float) $samples->avg('cpu_percent')),
            'cpu_p95' => $this->p95($samples->pluck('cpu_percent')->all()),
            'memory_avg' => (int) round((float) $samples->avg('memory_percent')),
            'memory_p95' => $this->p95($samples->pluck('memory_percent')->all()),
            'disk_max' => (int) $samples->max('disk_percent'),
        ];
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

    /** @param  list<mixed>  $values */
    private function p95(array $values): int
    {
        $values = array_map(intval(...), $values);
        sort($values);

        return $values[(int) max(0, ceil(count($values) * 0.95) - 1)];
    }
}
