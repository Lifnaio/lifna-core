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

    /**
     * Why a new site can't be created on this Core, or null when it can. A Core without Docker
     * (Laravel Cloud) can only host sites on Pods, and Pods can't run git-based sites yet.
     */
    public function newSiteRefusal(string $type): ?string
    {
        if (LocalDocker::enabled()) {
            return null;
        }
        if ($type !== 'new') {
            return 'Sites from a git repository can\'t be hosted yet. Start from a Drupal starter instead.';
        }
        if (! $this->hasRoomForNewSites()) {
            return 'No server is ready to host new sites yet. An administrator needs to add a Pod on the Servers page.';
        }

        return null;
    }

    /** Pods don't run MariaDB yet, so sites on a Core without Docker start on SQLite. */
    public function databaseDriverForNewSites(): string
    {
        return LocalDocker::enabled() ? 'mariadb' : 'sqlite';
    }

    private function hasRoomForNewSites(): bool
    {
        return config('lifna.pod.enabled')
            && Server::where('provider', '!=', 'local')
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->whereNull('user_id')
                ->whereNull('agency_id')
                ->whereIn('pool', ['production', 'shared'])
                ->get()
                ->contains(fn (Server $server): bool => in_array('environment.ensure@1', $server->capabilities ?? [], true));
    }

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
            ->withCount('environments')
            ->get()
            ->filter(fn (Server $server): bool => $server->acceptsSite($site)
                && in_array('environment.ensure@1', $server->capabilities ?? [], true));

        // A customer's own Pod comes first, then the role made for this kind of environment,
        // then whichever has the fewest environments and the most free memory.
        return $candidates->sortBy([
            fn (Server $a, Server $b): int => $b->isCustomerOwned() <=> $a->isCustomerOwned(),
            fn (Server $a, Server $b): int => ($a->pool === 'shared') <=> ($b->pool === 'shared'),
            fn (Server $a, Server $b): int => $a->environments_count <=> $b->environments_count,
            fn (Server $a, Server $b): int => ($a->usagePercent('memory') ?? 100) <=> ($b->usagePercent('memory') ?? 100),
        ])->first();
    }
}
