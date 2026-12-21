<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\PerformanceHour;
use App\Models\PerformanceRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class PerformanceService
{
    /** Upper bounds, in milliseconds, of every histogram bucket but the last, which is open-ended. */
    public const array BUCKETS_MS = [50, 100, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000, 10000];

    /** The buckets that together cover responses up to 500 ms, which Radar counts as fast. */
    public const int FAST_BUCKETS = 5;

    public const int FAST_MS = 500;

    private const int MAX_SAMPLES_PER_BATCH = 10000;

    private const int MAX_ROUTES_PER_HOUR_PER_BATCH = 50;

    private const int BATCHES_PER_MINUTE = 10;

    public function enabled(): bool
    {
        return config()->boolean('lifna.performance.enabled');
    }

    /**
     * Folds a batch of newline-delimited request samples into hourly rollups. Returns how
     * many samples were kept, or null when the environment is over its batch budget.
     */
    public function ingest(Environment $env, string $ndjson): ?int
    {
        $withinBudget = RateLimiter::attempt("performance:environment:{$env->id}", self::BATCHES_PER_MINUTE, fn (): bool => true, 60);
        if (! $withinBudget) {
            return null;
        }

        $now = CarbonImmutable::now();
        $hours = [];
        $routes = [];
        $kept = 0;

        foreach (explode("\n", $ndjson) as $line) {
            if ($kept >= self::MAX_SAMPLES_PER_BATCH) {
                break;
            }
            $sample = json_decode(trim($line), true);
            if (! is_array($sample)) {
                continue;
            }
            if (! is_numeric($sample['ms'] ?? null)) {
                continue;
            }

            $timestamp = is_numeric($sample['t'] ?? null) ? $this->int($sample['t']) : $now->getTimestamp();
            // A container clock that drifted, or a spool left over from yesterday, still lands in a visible hour.
            if ($timestamp > $now->addMinutes(5)->getTimestamp() || $timestamp < $now->subHours(3)->getTimestamp()) {
                $timestamp = $now->getTimestamp();
            }
            $hour = $now->setTimestamp($timestamp)->startOfHour()->getTimestamp();
            $ms = max(0, min($this->int($sample['ms']), 3_600_000));
            $status = $this->int($sample['status'] ?? 200);
            $serverError = $status >= 500;
            $clientError = $status >= 400 && $status < 500;
            $memory = max(0, $this->int($sample['mem'] ?? 0));

            $hours[$hour] ??= ['requests' => 0, 'total_ms' => 0, 'max_ms' => 0, 'server_errors' => 0, 'client_errors' => 0, 'max_memory_kb' => 0, 'histogram' => array_fill(0, count(self::BUCKETS_MS) + 1, 0)];
            $hours[$hour]['requests']++;
            $hours[$hour]['total_ms'] += $ms;
            $hours[$hour]['max_ms'] = max($hours[$hour]['max_ms'], $ms);
            $hours[$hour]['server_errors'] += (int) $serverError;
            $hours[$hour]['client_errors'] += (int) $clientError;
            $hours[$hour]['max_memory_kb'] = max($hours[$hour]['max_memory_kb'], $memory);
            $hours[$hour]['histogram'][$this->bucketFor($ms)]++;

            $method = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $this->string($sample['method'] ?? 'GET')) ?: 'GET', 0, 8));
            $key = $method . ' ' . $this->normalisePath($this->string($sample['path'] ?? '/') ?: '/');
            $routes[$hour][$key] ??= ['requests' => 0, 'total_ms' => 0, 'max_ms' => 0, 'server_errors' => 0];
            $routes[$hour][$key]['requests']++;
            $routes[$hour][$key]['total_ms'] += $ms;
            $routes[$hour][$key]['max_ms'] = max($routes[$hour][$key]['max_ms'], $ms);
            $routes[$hour][$key]['server_errors'] += (int) $serverError;

            $kept++;
        }

        DB::transaction(function () use ($env, $hours, $routes): void {
            foreach ($hours as $hour => $stats) {
                $row = PerformanceHour::where('environment_id', $env->id)->where('hour', CarbonImmutable::createFromTimestamp($hour))->lockForUpdate()->first();
                if (! $row instanceof PerformanceHour) {
                    PerformanceHour::create(['environment_id' => $env->id, 'hour' => CarbonImmutable::createFromTimestamp($hour)] + $stats);

                    continue;
                }

                $histogram = $row->histogram;
                foreach ($stats['histogram'] as $bucket => $count) {
                    $histogram[$bucket] = ($histogram[$bucket] ?? 0) + $count;
                }
                $row->update([
                    'requests' => $row->requests + $stats['requests'],
                    'total_ms' => $row->total_ms + $stats['total_ms'],
                    'max_ms' => max($row->max_ms, $stats['max_ms']),
                    'server_errors' => $row->server_errors + $stats['server_errors'],
                    'client_errors' => $row->client_errors + $stats['client_errors'],
                    'max_memory_kb' => max($row->max_memory_kb, $stats['max_memory_kb']),
                    'histogram' => $histogram,
                ]);
            }

            foreach ($routes as $hour => $byRoute) {
                uasort($byRoute, fn (array $a, array $b): int => $b['total_ms'] <=> $a['total_ms']);
                foreach (array_slice($byRoute, 0, self::MAX_ROUTES_PER_HOUR_PER_BATCH, true) as $key => $stats) {
                    [$method, $path] = explode(' ', $key, 2);
                    $row = PerformanceRoute::where('environment_id', $env->id)
                        ->where('hour', CarbonImmutable::createFromTimestamp($hour))
                        ->where('method', $method)
                        ->where('path', $path)
                        ->lockForUpdate()
                        ->first();
                    if (! $row instanceof PerformanceRoute) {
                        PerformanceRoute::create(['environment_id' => $env->id, 'hour' => CarbonImmutable::createFromTimestamp($hour), 'method' => $method, 'path' => $path] + $stats);

                        continue;
                    }
                    $row->update([
                        'requests' => $row->requests + $stats['requests'],
                        'total_ms' => $row->total_ms + $stats['total_ms'],
                        'max_ms' => max($row->max_ms, $stats['max_ms']),
                        'server_errors' => $row->server_errors + $stats['server_errors'],
                    ]);
                }
            }
        });

        return $kept;
    }

    /**
     * @return array{requests: int, avg_ms: ?int, p50_ms: ?int, p95_ms: ?int, max_ms: int, error_rate: ?float, server_errors: int, client_errors: int, fast_share: ?float, max_memory_mb: ?int, series: list<array{hour: CarbonImmutable, requests: int, p50_ms: ?int, p95_ms: ?int, server_errors: int, client_errors: int}>, slowest: list<array{method: string, path: string, requests: int, avg_ms: int, max_ms: int, server_errors: int}>}
     */
    public function summary(Environment $env, int $hours = 24): array
    {
        $from = CarbonImmutable::now()->startOfHour()->subHours($hours - 1);
        $rows = $env->performanceHours()->where('hour', '>=', $from)->get()->keyBy(fn (PerformanceHour $row): int => $row->hour->getTimestamp());

        $histogram = array_fill(0, count(self::BUCKETS_MS) + 1, 0);
        $series = [];
        for ($i = 0; $i < $hours; $i++) {
            $hour = $from->addHours($i);
            $row = $rows->get($hour->getTimestamp());
            if ($row instanceof PerformanceHour) {
                foreach ($row->histogram as $bucket => $count) {
                    $histogram[$bucket] = ($histogram[$bucket] ?? 0) + $this->int($count);
                }
            }
            $series[] = [
                'hour' => $hour,
                'requests' => $row instanceof PerformanceHour ? $row->requests : 0,
                'p50_ms' => $row instanceof PerformanceHour ? $this->percentile($row->histogram, 0.5, $row->max_ms) : null,
                'p95_ms' => $row instanceof PerformanceHour ? $this->percentile($row->histogram, 0.95, $row->max_ms) : null,
                'server_errors' => $row instanceof PerformanceHour ? $row->server_errors : 0,
                'client_errors' => $row instanceof PerformanceHour ? $row->client_errors : 0,
            ];
        }

        $requests = $this->int($rows->sum('requests'));
        $maxMs = $this->int($rows->max('max_ms'));

        $slowest = array_values($env->performanceRoutes()
            ->where('hour', '>=', $from)
            ->groupBy('method', 'path')
            ->havingRaw('SUM(requests) >= 3')
            ->selectRaw('method, path, SUM(requests) as requests, SUM(total_ms) as total_ms, MAX(max_ms) as max_ms, SUM(server_errors) as server_errors')
            ->orderByRaw('SUM(total_ms) * 1.0 / SUM(requests) DESC')
            ->limit(10)
            ->toBase()
            ->get()
            ->map(fn (object $route): array => [
                'method' => $this->string($route->method ?? ''),
                'path' => $this->string($route->path ?? ''),
                'requests' => $this->int($route->requests ?? 0),
                'avg_ms' => (int) round($this->int($route->total_ms ?? 0) / max(1, $this->int($route->requests ?? 0))),
                'max_ms' => $this->int($route->max_ms ?? 0),
                'server_errors' => $this->int($route->server_errors ?? 0),
            ])
            ->all());

        return [
            'requests' => $requests,
            'avg_ms' => $requests > 0 ? (int) round($this->int($rows->sum('total_ms')) / $requests) : null,
            'p50_ms' => $this->percentile($histogram, 0.5, $maxMs),
            'p95_ms' => $this->percentile($histogram, 0.95, $maxMs),
            'max_ms' => $maxMs,
            'error_rate' => $requests > 0 ? $this->int($rows->sum('server_errors')) / (float) $requests : null,
            'server_errors' => $this->int($rows->sum('server_errors')),
            'client_errors' => $this->int($rows->sum('client_errors')),
            'fast_share' => $requests > 0 ? array_sum(array_slice($histogram, 0, self::FAST_BUCKETS)) / (float) $requests : null,
            'max_memory_mb' => $requests > 0 ? (int) ceil($this->int($rows->max('max_memory_kb')) / 1024) : null,
            'series' => $series,
            'slowest' => $slowest,
        ];
    }

    /**
     * @return list<array{method: string, path: string, requests: int, avg_ms: int}>
     */
    public function busiest(Environment $env, int $hours = 24, int $limit = 5): array
    {
        $from = CarbonImmutable::now()->startOfHour()->subHours($hours - 1);

        return array_values($env->performanceRoutes()
            ->where('hour', '>=', $from)
            ->groupBy('method', 'path')
            ->selectRaw('method, path, SUM(requests) as requests, SUM(total_ms) as total_ms')
            ->orderByRaw('SUM(requests) DESC')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn (object $route): array => [
                'method' => $this->string($route->method ?? ''),
                'path' => $this->string($route->path ?? ''),
                'requests' => $this->int($route->requests ?? 0),
                'avg_ms' => (int) round($this->int($route->total_ms ?? 0) / max(1, $this->int($route->requests ?? 0))),
            ])
            ->all());
    }

    /**
     * Reads a percentile back from bucket counts, interpolating inside the bucket it falls in.
     *
     * @param  array<int, int>  $histogram
     */
    public function percentile(array $histogram, float $quantile, int $maxMs): ?int
    {
        $total = array_sum($histogram);
        if ($total === 0) {
            return null;
        }

        $rank = $quantile * $total;
        $seen = 0;
        foreach (array_values($histogram) as $bucket => $count) {
            if ($count > 0 && $seen + $count >= $rank) {
                $lower = $bucket === 0 ? 0 : (self::BUCKETS_MS[$bucket - 1] ?? 0);
                $upper = self::BUCKETS_MS[$bucket] ?? max($maxMs, $lower);
                $upper = min($upper, max($maxMs, $lower));

                return (int) round($lower + ($upper - $lower) * (($rank - $seen) / $count));
            }
            $seen += $count;
        }

        return $maxMs;
    }

    /** Collapses IDs and hashes so /node/12 and /node/13 count as one page. */
    public function normalisePath(string $path): string
    {
        $path = '/' . ltrim((string) parse_url($path, PHP_URL_PATH), '/');
        $segments = array_map(function (string $segment): string {
            if (preg_match('/^\d+$/', $segment)) {
                return '{id}';
            }
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $segment) || preg_match('/^(?=.*\d)[A-Za-z0-9_-]{24,}$/', $segment)) {
                return '{token}';
            }

            return $segment;
        }, explode('/', $path));

        return mb_substr(implode('/', $segments), 0, 255);
    }

    public static function formatDuration(?int $ms): string
    {
        if ($ms === null) {
            return '–';
        }

        return $ms >= 1000 ? number_format($ms / 1000, $ms >= 10000 ? 0 : 1) . ' s' : $ms . ' ms';
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function bucketFor(int $ms): int
    {
        foreach (self::BUCKETS_MS as $index => $upper) {
            if ($ms <= $upper) {
                return $index;
            }
        }

        return count(self::BUCKETS_MS);
    }
}
