<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;
use App\Services\ServerUsageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * What the provider knows about a server that its agent doesn't report: whole-server backups and network use.
 * Only Hetzner is read; servers elsewhere return null and the page leaves these parts out.
 *
 * @phpstan-type Details array{os: string|null, traffic_out: int|null, traffic_included: int|null, backup_window: string|null, backups: list<array{created: string, status: string, size_gb: float}>}
 * @phpstan-type Network array{in: list<float|null>, out: list<float|null>}
 */
class ServerInsights
{
    // Backups are daily, so a newest one older than this means a run was missed.
    private const int OVERDUE_HOURS = 48;

    public function __construct(private readonly HetznerCloudProvider $hetzner, private readonly ServerUsageService $usage) {}

    public function supports(Server $server): bool
    {
        return $server->provider === 'hetzner' && $server->provider_server_id !== null && filled(config('lifna.hetzner.api_token'));
    }

    /** @return Details|null null when the provider isn't read, or could not be reached just now */
    public function details(Server $server): ?array
    {
        if (! $this->supports($server)) {
            return null;
        }

        /** @var Details|null */
        return $this->remember("lifna.server-details.{$server->id}.{$server->provider_server_id}", 300, fn (): array => $this->hetzner->details($server));
    }

    /**
     * Average bytes per second in and out, one figure per bucket of the usage graphs so both share a time axis.
     *
     * @return Network|null
     */
    public function network(Server $server, string $range): ?array
    {
        if (! $this->supports($server)) {
            return null;
        }
        [$start, $end, $bucket] = $this->usage->buckets($range);

        /** @var Network|null */
        return $this->remember("lifna.server-network.{$server->id}.{$server->provider_server_id}.{$bucket}.{$end}", 300, function () use ($server, $start, $end, $bucket): array {
            // Two readings a bucket keeps every range under Hetzner's 500 samples a request.
            $samples = $this->hetzner->networkUsage($server, Carbon::createFromTimestamp($start), now(), intdiv($bucket, 2));

            return ['in' => $this->bucketed($samples['in'], $start, $end, $bucket), 'out' => $this->bucketed($samples['out'], $start, $end, $bucket)];
        });
    }

    /**
     * How the provider's daily backups of the whole server are doing, or null when the provider isn't read.
     *
     * @param  Details|null  $details
     * @return array{state: 'ok'|'waiting'|'overdue'|'off'|'unknown', latest: Carbon|null, size_gb: float|null, kept: int, window: string|null}|null
     */
    public function backupStatus(Server $server, ?array $details): ?array
    {
        if (! $this->supports($server)) {
            return null;
        }
        if ($details === null) {
            return ['state' => 'unknown', 'latest' => null, 'size_gb' => null, 'kept' => 0, 'window' => null];
        }

        $finished = collect($details['backups'])->where('status', 'available')->sortByDesc(fn (array $backup): int => Carbon::parse($backup['created'])->getTimestamp())->values();
        $newest = $finished->first();
        $latest = $newest === null ? null : Carbon::parse($newest['created']);
        $overdueBefore = now()->subHours(self::OVERDUE_HOURS);

        return [
            'state' => match (true) {
                $details['backup_window'] === null => 'off',
                $latest instanceof Carbon => $latest->lt($overdueBefore) ? 'overdue' : 'ok',
                default => 'waiting',
            },
            'latest' => $latest,
            'size_gb' => $newest['size_gb'] ?? null,
            'kept' => $finished->count(),
            // Hetzner gives the hours as "22-02", in UTC.
            'window' => $details['backup_window'] !== null && preg_match('/^(\d{2})-(\d{2})$/', $details['backup_window'], $hours) === 1 ? "{$hours[1]}:00–{$hours[2]}:00 UTC" : null,
        ];
    }

    /**
     * @param  list<array{int, float}>  $samples
     * @return list<float|null>
     */
    private function bucketed(array $samples, int $start, int $end, int $bucket): array
    {
        $grouped = [];
        foreach ($samples as [$at, $value]) {
            $grouped[intdiv($at, $bucket) * $bucket][] = $value;
        }

        $values = [];
        for ($at = $start; $at <= $end; $at += $bucket) {
            $values[] = isset($grouped[$at]) ? array_sum($grouped[$at]) / count($grouped[$at]) : null;
        }

        return $values;
    }

    /**
     * Failures are kept for a minute too, so an outage at the provider doesn't hold up every page load.
     *
     * @param  callable(): array<mixed>  $fetch
     * @return array<mixed>|null
     */
    private function remember(string $key, int $seconds, callable $fetch): ?array
    {
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached === [] ? null : $cached;
        }

        try {
            $value = $fetch();
        } catch (\Throwable $e) {
            Log::warning('Could not read server figures from the provider', ['key' => $key, 'error' => $e->getMessage()]);
            Cache::put($key, [], 60);

            return null;
        }
        Cache::put($key, $value, $seconds);

        return $value;
    }
}
