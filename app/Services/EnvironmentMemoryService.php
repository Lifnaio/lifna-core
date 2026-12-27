<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * How much memory each environment on a Pod may use. Everyone gets the standard cap; on a server with
 * room to spare, live sites share what is left, so a bigger server helps the busy site it was bought for.
 *
 * A cap only ever rises above the standard one when every environment's cap, the databases and the
 * system all fit in the server's memory together.
 */
class EnvironmentMemoryService
{
    public const string CAPABILITY = 'environment.limits@1';

    // Ubuntu, Docker, the Pod agent and the router.
    private const int SYSTEM_MB = 1024;

    // Each site's MariaDB and Redis, which run without a cap of their own.
    private const int SITE_SIDECARS_MB = 768;

    // Capacity is what the kernel leaves of the size on sale, e.g. 7.6 GB of 8.
    private const float USABLE_SHARE = 0.94;

    // Rounding down keeps small changes in reported capacity from moving every cap.
    private const int STEP_MB = 256;

    public function __construct(private readonly PodJobRunner $runner) {}

    /** The cap to create this environment's container with, or null for the standard one. */
    public function raisedCapFor(Environment $env, Server $server): ?int
    {
        return $env->isProduction() && $this->settled($server) ? $this->raisedCap($server, $this->reportedMb($server), $env) : null;
    }

    /** Brings every environment on the server to its cap, lowering before raising so they never overlap. */
    public function sync(Server $server): void
    {
        if (! $this->settled($server) || $this->reportedMb($server) === 0) {
            return;
        }
        $this->apply($server, $this->raisedCap($server, $this->reportedMb($server)));
    }

    /**
     * Before the server moves to a smaller size: brings caps down to what will fit there, so its sites
     * start on it within its memory. False when one couldn't be lowered, and the move must not go ahead.
     */
    public function lowerFor(Server $server, float $memoryGb): bool
    {
        $target = (int) floor($memoryGb * 1024 * self::USABLE_SHARE);

        return $this->apply($server, $this->raisedCap($server, $target), restarting: true);
    }

    private function apply(Server $server, ?int $raised, bool $restarting = false): bool
    {
        $changes = $this->environments($server)
            ->map(fn (Environment $env): array => ['env' => $env, 'from' => $env->memory_cap_mb ?? 0, 'to' => $env->isProduction() ? ($raised ?? 0) : 0])
            ->filter(fn (array $change): bool => $restarting ? $change['to'] < $change['from'] : $change['to'] !== $change['from'])
            ->sortBy(fn (array $change): int => $change['to'] - $change['from']);

        foreach ($changes as $change) {
            // Raising the rest after one failed to come down could promise more memory than there is.
            if (! $this->setCap($server, $change['env'], $change['to'] ?: null, $restarting)) {
                return false;
            }
        }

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

    /** The same share for each live environment, or null when it wouldn't beat the standard cap. */
    private function raisedCap(Server $server, int $memoryMb, ?Environment $joining = null): ?int
    {
        $standard = $this->standardMb();
        $environments = $this->environments($server);
        if ($joining instanceof Environment && ! $environments->contains($joining)) {
            $environments->push($joining);
        }
        $live = $environments->filter(fn (Environment $env): bool => $env->isProduction())->count();
        if ($standard === null || $live === 0) {
            return null;
        }

        $reserved = self::SYSTEM_MB
            + $environments->pluck('site_id')->unique()->count() * self::SITE_SIDECARS_MB
            + ($environments->count() - $live) * $standard
            + $this->addOnsMb($environments);
        $share = intdiv(intdiv(max(0, $memoryMb - $reserved), $live), self::STEP_MB) * self::STEP_MB;

        return $share > $standard ? $share : null;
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
