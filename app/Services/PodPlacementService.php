<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * Chooses the Pod a new environment should run on, from the roles operators gave their Pods.
 * Returns null when no Pod fits, so the environment stays on Core's own host.
 */
class PodPlacementService
{
    public function __construct(private readonly PodSiteProvisioningService $pods) {}

    public function choose(Environment $env): ?Server
    {
        $site = $env->site;
        if (! config('lifna.pod.enabled') || ! $site instanceof Site || $this->pods->unsupportedSiteReason($site) !== null) {
            return null;
        }

        $pools = $env->type === 'production' ? ['production', 'shared'] : ['preview', 'shared'];
        /** @var Collection<int, Server> $candidates */
        $candidates = Server::where('provider', '!=', 'local')
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereIn('pool', $pools)
            ->where(fn ($q) => $q->whereNull('agency_id')->orWhere('agency_id', $site->agency_id))
            ->withCount('environments')
            ->get()
            ->filter(fn (Server $server): bool => in_array('environment.ensure@1', $server->capabilities ?? [], true));

        // A customer's own Pod comes first, then the role made for this kind of environment,
        // then whichever has the fewest environments and the most free memory.
        return $candidates->sortBy([
            fn (Server $a, Server $b): int => ($b->agency_id !== null) <=> ($a->agency_id !== null),
            fn (Server $a, Server $b): int => ($a->pool === 'shared') <=> ($b->pool === 'shared'),
            fn (Server $a, Server $b): int => $a->environments_count <=> $b->environments_count,
            fn (Server $a, Server $b): int => ($a->usagePercent('memory') ?? 100) <=> ($b->usagePercent('memory') ?? 100),
        ])->first();
    }
}
