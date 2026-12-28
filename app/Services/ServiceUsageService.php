<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\ServiceUsageHour;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Keeps what each of a site's containers (web server, database, cache, search, queue) used, from the
 * readings Pods add to a heartbeat every five minutes, and reads it back for the Usage page.
 *
 * @phpstan-type ServiceRow array{service: string, name: string, note: string, environment: string|null, current: bool, cpu: float, cpu_average: float, cpu_max: float, memory: int, memory_max: int, memory_limit: int}
 * @phpstan-type ServiceSeries array{name: string, cpu: list<float|null>, memory: list<float|null>}
 */
class ServiceUsageService
{
    /** In the order the page lists them. */
    public const array SERVICES = [
        'web' => ['name' => 'Web server', 'note' => 'PHP and Apache'],
        'database' => ['name' => 'MariaDB', 'note' => 'MySQL-compatible database'],
        'cache' => ['name' => 'Valkey', 'note' => 'Redis-compatible cache'],
        'search' => ['name' => 'Meilisearch', 'note' => 'Search'],
        'queue' => ['name' => 'RabbitMQ', 'note' => 'Message queue'],
    ];

    public const array RANGES = [
        '24h' => ['hours' => 24, 'bucket_hours' => 1, 'label' => '24 hours'],
        '7d' => ['hours' => 168, 'bucket_hours' => 2, 'label' => '7 days'],
        '30d' => ['hours' => 720, 'bucket_hours' => 6, 'label' => '30 days'],
    ];

    // Readings come every five minutes; after three missed ones a figure is no longer "now".
    private const int CURRENT_MINUTES = 20;

    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    public static function range(mixed $range): string
    {
        return is_string($range) && array_key_exists($range, self::RANGES) ? $range : '24h';
    }

    /**
     * Adds one reading per container. A Pod only gets to report on sites that run on it, and a reading that
     * makes no sense is skipped rather than refused, because refusing it would lose the heartbeat too.
     *
     * @param  array<mixed>  $readings
     */
    public function record(Server $server, array $readings): void
    {
        if ($readings === []) {
            return;
        }

        $expected = $this->containersOn($server);
        $cores = $server->capacity['cpu_cores'] ?? 1;
        $cores = is_numeric($cores) ? max(1, (int) $cores) : 1;
        $hour = now()->startOfHour();
        $hours = ServiceUsageHour::where('server_id', $server->id)->where('hour', $hour)->get()->keyBy('container');

        foreach ($readings as $reading) {
            if (! is_array($reading)) {
                continue;
            }
            if (! is_string($reading['container'] ?? null)) {
                continue;
            }
            if (! isset($expected[$reading['container']])) {
                continue;
            }
            if (! is_numeric($reading['cpu_percent'] ?? null)) {
                continue;
            }
            if (! is_numeric($reading['memory_bytes'] ?? null)) {
                continue;
            }
            $cpu = round(min(100, max(0, (float) $reading['cpu_percent'] / $cores)), 2);
            $memory = max(0, (int) $reading['memory_bytes']);
            $limit = is_numeric($reading['memory_limit_bytes'] ?? null) ? max(0, (int) $reading['memory_limit_bytes']) : 0;

            $row = $hours->get($reading['container']) ?? new ServiceUsageHour([
                'server_id' => $server->id, 'container' => $reading['container'], 'hour' => $hour,
                'samples' => 0, 'cpu_total' => 0, 'cpu_max' => 0, 'memory_total' => 0, 'memory_max' => 0,
            ]);
            $row->fill([
                ...$expected[$reading['container']],
                'samples' => $row->samples + 1,
                'cpu_total' => $row->cpu_total + $cpu,
                'cpu_max' => max($row->cpu_max, $cpu),
                'cpu_last' => $cpu,
                'memory_total' => $row->memory_total + $memory,
                'memory_max' => max($row->memory_max, $memory),
                'memory_last' => $memory,
                'memory_limit' => $limit,
                'recorded_at' => now(),
            ])->save();
            $hours->put($reading['container'], $row);
        }
    }

    /**
     * What the site's services used, per server because CPU is a share of the server it ran on. The server
     * with Production comes first.
     *
     * @return list<array{server: Server, rows: list<ServiceRow>, labels: list<string>, series: list<ServiceSeries>}>
     */
    public function report(Site $site, string $range): array
    {
        $range = self::range($range);
        $bucket = self::RANGES[$range]['bucket_hours'] * 3600;
        $end = intdiv(now()->getTimestamp(), $bucket) * $bucket;
        $start = $end - self::RANGES[$range]['hours'] * 3600 + $bucket;

        $hours = ServiceUsageHour::with(['server', 'environment'])
            ->where('site_id', $site->id)
            ->where('hour', '>=', Carbon::createFromTimestamp($start))
            ->orderBy('hour')
            ->get()
            // A deleted environment's figures go with it.
            ->filter(fn (ServiceUsageHour $row): bool => $row->environment_id === null || $row->environment instanceof Environment);

        $order = array_flip($site->hostingServers()->map(fn (Server $server): int => $server->id)->all());

        return array_values($hours->groupBy('server_id')
            ->sortBy(fn (Collection $rows, int|string $serverId): int => $order[(int) $serverId] ?? PHP_INT_MAX)
            ->map(fn (Collection $rows): array => [
                'server' => $rows->firstOrFail()->server,
                'rows' => $this->rows($rows),
                'labels' => array_map(
                    fn (int $at): string => Carbon::createFromTimestamp($at)->format($range === '30d' ? 'D j M' : 'D H:i'),
                    range($start, $end, $bucket),
                ),
                'series' => $this->series($rows, $start, $end, $bucket),
            ])->all());
    }

    /**
     * @param  Collection<int, ServiceUsageHour>  $hours
     * @return list<ServiceRow>
     */
    private function rows(Collection $hours): array
    {
        $rows = [];
        foreach ($hours->groupBy('container') as $container => $own) {
            $latest = $own->last();
            if (! $latest instanceof ServiceUsageHour) {
                continue;
            }
            if (! isset(self::SERVICES[$latest->service])) {
                continue;
            }
            $position = array_search($latest->service, array_keys(self::SERVICES), true);
            $rows[$position . ($latest->environment?->isProduction() ? '-0-' : '-1-') . $container] = [
                'service' => $latest->service,
                'name' => self::SERVICES[$latest->service]['name'],
                'note' => self::SERVICES[$latest->service]['note'],
                'environment' => $latest->environment?->label(),
                'current' => $latest->recorded_at->gt(now()->subMinutes(self::CURRENT_MINUTES)),
                'cpu' => $latest->cpu_last,
                'cpu_average' => $this->averageCpu($own),
                'cpu_max' => max([0.0, ...$own->map(fn (ServiceUsageHour $row): float => $row->cpu_max)->all()]),
                'memory' => $latest->memory_last,
                'memory_max' => max([0, ...$own->map(fn (ServiceUsageHour $row): int => $row->memory_max)->all()]),
                'memory_limit' => $latest->memory_limit,
            ];
        }
        ksort($rows);

        return array_values($rows);
    }

    /**
     * One line per kind of service, with its environments added together. A bucket nobody measured stays null.
     *
     * @param  Collection<int, ServiceUsageHour>  $hours
     * @return list<ServiceSeries>
     */
    private function series(Collection $hours, int $start, int $end, int $bucket): array
    {
        $series = [];
        foreach (self::SERVICES as $key => $service) {
            $rows = $hours->where('service', $key);
            if ($rows->isEmpty()) {
                continue;
            }
            $grouped = $rows->groupBy(fn (ServiceUsageHour $row): int => intdiv($row->hour->getTimestamp(), $bucket) * $bucket);
            $cpu = $memory = [];
            for ($at = $start; $at <= $end; $at += $bucket) {
                $containers = $grouped->get($at)?->groupBy('container');
                $cpu[] = $containers === null ? null : round(array_sum($containers->map(fn (Collection $own): float => $this->averageCpu($own))->all()), 2);
                $memory[] = $containers === null ? null : round(array_sum($containers->map(fn (Collection $own): float => $this->averageMemory($own))->all()));
            }
            $series[] = ['name' => $service['name'], 'cpu' => $cpu, 'memory' => $memory];
        }

        return $series;
    }

    /** @param  Collection<int, ServiceUsageHour>  $hours */
    private function averageCpu(Collection $hours): float
    {
        return round(array_sum($hours->map(fn (ServiceUsageHour $row): float => $row->cpu_total)->all()) / $this->samples($hours), 2);
    }

    /** @param  Collection<int, ServiceUsageHour>  $hours */
    private function averageMemory(Collection $hours): float
    {
        return array_sum($hours->map(fn (ServiceUsageHour $row): int => $row->memory_total)->all()) / $this->samples($hours);
    }

    /** @param  Collection<int, ServiceUsageHour>  $hours */
    private function samples(Collection $hours): int
    {
        return max(1, array_sum($hours->map(fn (ServiceUsageHour $row): int => $row->samples)->all()));
    }

    /** @return array<string, array{site_id: int, environment_id: int|null, service: string}> */
    private function containersOn(Server $server): array
    {
        $containers = [];
        foreach ($server->environments()->with('site')->get() as $env) {
            if (! $env->site instanceof Site) {
                continue;
            }
            $own = ['site_id' => $env->site_id, 'environment_id' => $env->id];
            $shared = ['site_id' => $env->site_id, 'environment_id' => null];
            $containers[$this->provisioner->containerNameFor($env)] = [...$own, 'service' => 'web'];
            $containers[$this->provisioner->meilisearchContainerNameFor($env)] = [...$own, 'service' => 'search'];
            $containers[$this->provisioner->rabbitmqContainerNameFor($env)] = [...$own, 'service' => 'queue'];
            $containers['lifna-' . $env->site->slug . '-db'] = [...$shared, 'service' => 'database'];
            $containers['lifna-' . $env->site->slug . '-redis'] = [...$shared, 'service' => 'cache'];
        }

        return $containers;
    }
}
