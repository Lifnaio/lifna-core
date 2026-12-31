<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ResourcePreset;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * How much memory each environment on a Pod, and each site's database and cache, may use. Everyone gets the
 * standard amounts; on a server with room to spare, live sites share what is left, so a bigger server helps the
 * busy site it was bought for.
 *
 * Every live environment brings its site the same share, and the site's preset only decides how that share is
 * split between its own containers. So whatever one site chooses, its neighbours keep what they have, and
 * everything promised on a server fits in its memory together.
 *
 * @phpstan-type ServiceSizes array{database_mb: int, cache_mb: int, database_cpu_shares: int}
 * @phpstan-type Plan array{web: array<int, int|null>, sites: array<int, ServiceSizes>}
 */
class EnvironmentMemoryService
{
    public const string CAPABILITY = 'environment.limits@1';

    public const string SERVICES_CAPABILITY = 'site.resources@1';

    // Ubuntu, Docker, the Pod agent and the router.
    private const int SYSTEM_MB = 1024;

    // Each site's MariaDB and cache at their standard sizes, with what MariaDB needs beside its buffer pool.
    private const int SITE_SIDECARS_MB = 768;

    // MariaDB's own default.
    private const int DATABASE_MB = 128;

    private const int CACHE_MB = 256;

    // Connections, sort buffers and fragmentation come on top of the size MariaDB and Valkey are told.
    private const float SERVICE_USABLE_SHARE = 0.8;

    private const int DATABASE_STEP_MB = 128;

    private const int CACHE_STEP_MB = 64;

    // Docker's default, which every other container has.
    private const int STANDARD_CPU_SHARES = 1024;

    // Sizes are sent again now and then, for a sidecar that was recreated or lost its limit in a restart.
    private const int RESEND_HOURS = 6;

    // Capacity is what the kernel leaves of the size on sale, e.g. 7.6 GB of 8.
    private const float USABLE_SHARE = 0.94;

    // Rounding down keeps small changes in reported capacity from moving every cap.
    private const int STEP_MB = 256;

    public function __construct(private readonly PodJobRunner $runner) {}

    /** The cap to create this environment's container with, or null for the standard one. */
    public function raisedCapFor(Environment $env, Server $server): ?int
    {
        return $env->isProduction() && $this->settled($server) ? $this->plan($server, $this->reportedMb($server), $env)['web'][$env->id] ?? null : null;
    }

    /** What a new cache for the site starts with, in megabytes. 0 is no limit. */
    public function cacheLimitFor(Site $site, Server $server): int
    {
        if (! $this->sizesServices($server)) {
            return 0;
        }

        return SiteResource::query()->where('site_id', $site->id)->where('server_id', $server->id)->first()->cache_mb ?? self::CACHE_MB;
    }

    /** Whether databases and caches on this server are sized too, or only the web servers. */
    public function sizesServices(Server $server): bool
    {
        $on = array_map(trim(...), explode(',', config()->string('lifna.pod.size_services_on', '')));

        return (in_array('all', $on, true) || in_array($server->slug, $on, true)) && $server->hasCapabilities([self::CAPABILITY, self::SERVICES_CAPABILITY]);
    }

    /**
     * What each preset would give the site's live environment on its server, or null when the server doesn't size
     * services or its size isn't known.
     *
     * @return array{presets: array<string, array{web_mb: int, database_mb: int|null, cache_mb: int|null}>, neighbours: int}|null
     */
    public function presetsFor(Site $site): ?array
    {
        $live = $site->environments()->where('type', 'production')->whereNotNull('server_id')->first();
        $server = $live instanceof Environment ? Server::query()->where('id', $live->server_id)->first() : null;
        $standard = $this->standardMb();
        if (! $live instanceof Environment || ! $server instanceof Server || $standard === null || ! $this->sizesServices($server) || $this->reportedMb($server) === 0) {
            return null;
        }
        $presets = [];
        foreach (ResourcePreset::cases() as $preset) {
            $plan = $this->plan($server, $this->reportedMb($server), choosing: [$site->id => $preset]);
            $sizes = $plan['sites'][$site->id];
            $presets[$preset->value] = [
                'web_mb' => $plan['web'][$live->id] ?? $standard,
                'database_mb' => $site->usesMariadb() ? $sizes['database_mb'] : null,
                'cache_mb' => $site->redis_enabled ? $sizes['cache_mb'] : null,
            ];
        }

        return ['presets' => $presets, 'neighbours' => $this->environments($server)->pluck('site_id')->unique()->count() - 1];
    }

    /** Brings every environment, database and cache on the server to its size, lowering before raising so they never overlap. */
    public function sync(Server $server): void
    {
        if (! $this->settled($server) || $this->reportedMb($server) === 0) {
            return;
        }
        $plan = $this->plan($server, $this->reportedMb($server));
        if ($this->lower($server, $plan)) {
            $this->raise($server, $plan);
        }
    }

    /**
     * Before the server moves to a smaller size: brings everything down to what will fit there, so its sites
     * start on it within its memory. False when one couldn't be lowered, and the move must not go ahead.
     */
    public function lowerFor(Server $server, float $memoryGb): bool
    {
        return $this->lower($server, $this->plan($server, (int) floor($memoryGb * 1024 * self::USABLE_SHARE)), restarting: true);
    }

    /**
     * Raising the rest after one failed to come down could promise more memory than there is, so it stops there.
     *
     * @param  Plan  $plan
     */
    private function lower(Server $server, array $plan, bool $restarting = false): bool
    {
        foreach ($this->environments($server) as $env) {
            $cap = $plan['web'][$env->id] ?? null;
            if (($cap ?? 0) < ($env->memory_cap_mb ?? 0) && ! $this->setCap($server, $env, $cap, $restarting)) {
                return false;
            }
        }
        foreach ($this->sized($server, $plan) as [$site, $sizes, $now]) {
            // A site Lifna hasn't sized yet has MariaDB's default and a cache without a limit.
            $database = min($sizes['database_mb'], $now->database_mb ?? self::DATABASE_MB);
            $cache = min($sizes['cache_mb'], $now->cache_mb ?? PHP_INT_MAX);
            $lower = ! $now instanceof SiteResource || $database < $now->database_mb || $cache < $now->cache_mb;
            if ($lower && ! $this->setSizes($server, $site, ['database_mb' => $database, 'cache_mb' => $cache] + $sizes)) {
                return false;
            }
        }

        return true;
    }

    /** @param  Plan  $plan */
    private function raise(Server $server, array $plan): void
    {
        foreach ($this->environments($server) as $env) {
            $cap = $plan['web'][$env->id] ?? null;
            if ($cap !== null && $cap > ($env->memory_cap_mb ?? 0)) {
                $this->setCap($server, $env, $cap, false);
            }
        }
        foreach ($this->sized($server, $plan) as [$site, $sizes, $now]) {
            $same = $now instanceof SiteResource && $now->only(array_keys($sizes)) === $sizes;
            if (! $same || $now->applied_at->lt(now()->subHours(self::RESEND_HOURS))) {
                $this->setSizes($server, $site, $sizes);
            }
        }
    }

    /**
     * The sites whose database or cache Lifna sizes on this server, with what they should have and what they were last given.
     *
     * @param  Plan  $plan
     * @return list<array{Site, ServiceSizes, SiteResource|null}>
     */
    private function sized(Server $server, array $plan): array
    {
        $applied = SiteResource::query()->where('server_id', $server->id)->get()->keyBy('site_id');
        $sized = [];
        foreach ($this->environments($server)->unique('site_id') as $env) {
            $site = $env->site;
            if ($site instanceof Site && isset($plan['sites'][$site->id]) && ($site->usesMariadb() || $site->redis_enabled)
                && ($this->sizesServices($server) || $applied->has($site->id))) {
                $sized[] = [$site, $plan['sites'][$site->id], $applied->get($site->id)];
            }
        }

        return $sized;
    }

    /** @param  ServiceSizes  $sizes */
    private function setSizes(Server $server, Site $site, array $sizes): bool
    {
        $run = $this->runner->run($server, 'site.resources', array_filter([
            'site' => $site->slug,
            'database' => $site->usesMariadb() ? [
                'container' => "lifna-{$site->slug}-db",
                'buffer_pool_mb' => $sizes['database_mb'],
                'cpu_shares' => $sizes['database_cpu_shares'],
            ] : null,
            'cache' => $site->redis_enabled ? ['container' => "lifna-{$site->slug}-redis", 'max_memory_mb' => $sizes['cache_mb']] : null,
        ]), null, 120);
        if (! $run['success']) {
            Log::warning('Could not change the size of a site\'s database or cache', ['server' => $server->slug, 'site' => $site->id, 'sizes' => $sizes, 'error' => $run['error']]);

            return false;
        }
        SiteResource::query()->updateOrCreate(['site_id' => $site->id, 'server_id' => $server->id], $sizes + ['applied_at' => now()]);

        return true;
    }

    private function setCap(Server $server, Environment $env, ?int $capMb, bool $restarting): bool
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return true;
        }
        $run = $this->runner->run($server, 'environment.limits', [
            'site' => $site->slug,
            'container' => "lifna-{$site->slug}-{$env->slug}",
            'limits' => ['memory' => $capMb !== null ? "{$capMb}m" : config()->string('lifna.pod.environment_memory')],
            'force' => $restarting,
        ], $env, 30);
        if (! $run['success']) {
            Log::warning('Could not change a site\'s memory cap', ['server' => $server->slug, 'environment' => $env->id, 'cap_mb' => $capMb, 'error' => $run['error']]);

            return false;
        }
        $env->update(['memory_cap_mb' => $capMb]);

        return true;
    }

    /**
     * What everything on the server should have with this much memory. A null web cap is the standard one.
     *
     * @param  array<int, ResourcePreset>  $choosing  presets to try out, by site
     * @return Plan
     */
    private function plan(Server $server, int $memoryMb, ?Environment $joining = null, array $choosing = []): array
    {
        $environments = $this->environments($server);
        if ($joining instanceof Environment && ! $environments->contains($joining)) {
            $environments->push($joining);
        }
        $share = $this->spareShareMb($environments, $memoryMb);
        $sizesServices = $this->sizesServices($server);
        $alone = $environments->pluck('site_id')->unique()->count() === 1;

        $plan = ['web' => [], 'sites' => []];
        foreach ($environments->groupBy('site_id') as $siteId => $own) {
            $site = $own->first()?->site;
            $site = $site instanceof Site ? $site : null;
            $live = $own->filter(fn (Environment $env): bool => $env->isProduction());
            $preset = $choosing[(int) $siteId] ?? $site->resource_preset ?? ResourcePreset::Balanced;
            $spare = $share * $live->count();
            $database = $sizesServices && $site?->usesMariadb() ? intdiv($spare * $preset->databaseShare(), 100) : 0;
            $cache = $sizesServices && $site?->redis_enabled ? intdiv($spare * $preset->cacheShare(), 100) : 0;

            $plan['sites'][(int) $siteId] = [
                'database_mb' => self::DATABASE_MB + $this->usable($database, self::DATABASE_STEP_MB),
                'cache_mb' => self::CACHE_MB + $this->usable($cache, self::CACHE_STEP_MB),
                // CPU weight can't be kept inside one site's share, so beside other sites every database gets the same.
                'database_cpu_shares' => match (true) {
                    ! $sizesServices => self::STANDARD_CPU_SHARES,
                    $alone => $preset->databaseCpuShares(),
                    default => ResourcePreset::Balanced->databaseCpuShares(),
                },
            ];
            $standard = $this->standardMb() ?? 0;
            foreach ($live as $env) {
                $cap = intdiv($standard + intdiv($spare - $database - $cache, $live->count()), self::STEP_MB) * self::STEP_MB;
                $plan['web'][$env->id] = $standard > 0 && $cap > $standard ? $cap : null;
            }
        }

        return $plan;
    }

    private function usable(int $megabytes, int $step): int
    {
        return intdiv((int) floor($megabytes * self::SERVICE_USABLE_SHARE), $step) * $step;
    }

    /**
     * What each live environment brings its site on top of the standard sizes.
     *
     * @param  Collection<int, Environment>  $environments
     */
    private function spareShareMb(Collection $environments, int $memoryMb): int
    {
        $standard = $this->standardMb();
        $live = $environments->filter(fn (Environment $env): bool => $env->isProduction())->count();
        if ($standard === null || $live === 0) {
            return 0;
        }
        $reserved = self::SYSTEM_MB
            + $environments->pluck('site_id')->unique()->count() * self::SITE_SIDECARS_MB
            + $environments->count() * $standard
            + $this->addOnsMb($environments);

        return intdiv(max(0, $memoryMb - $reserved), $live);
    }

    /** @param  Collection<int, Environment>  $environments */
    private function addOnsMb(Collection $environments): int
    {
        $total = 0;
        foreach ($environments as $env) {
            $site = $env->site;
            $total += $site instanceof Site && $site->meilisearch_enabled ? $this->toMb(config()->string('lifna.meilisearch.memory')) ?? 0 : 0;
            $total += $site instanceof Site && $site->rabbitmq_enabled ? $this->toMb(config()->string('lifna.rabbitmq.memory')) ?? 0 : 0;
        }

        return $total;
    }

    /**
     * Whether the reported capacity can be trusted to be the server's size, and the Pod can lower a cap
     * again. Just after a resize the last heartbeat still describes the old size.
     */
    private function settled(Server $server): bool
    {
        return $server->hasCapabilities([self::CAPABILITY]) && $server->status === 'active' && ! $server->isResizing()
            && ($server->last_resized_at === null || $server->last_heartbeat_at?->gt($server->last_resized_at) === true);
    }

    /**
     * Stopped ones count too, because they can start again at any moment.
     *
     * @return Collection<int, Environment>
     */
    private function environments(Server $server): Collection
    {
        return $server->environments()->with('site')->orderBy('id')->get();
    }

    private function reportedMb(Server $server): int
    {
        $bytes = $server->capacity['memory_bytes'] ?? null;

        return is_numeric($bytes) ? (int) floor((float) $bytes / 1024 ** 2) : 0;
    }

    private function standardMb(): ?int
    {
        $standard = config('lifna.pod.environment_memory');

        return is_string($standard) ? $this->toMb($standard) : null;
    }

    /** Docker's notation (512m, 2g) in megabytes. */
    private function toMb(string $memory): ?int
    {
        if (preg_match('/^(\d+)([kmg])$/i', trim($memory), $parts) !== 1) {
            return null;
        }

        return match (strtolower($parts[2])) {
            'k' => intdiv((int) $parts[1], 1024),
            'g' => (int) $parts[1] * 1024,
            default => (int) $parts[1],
        };
    }
}
