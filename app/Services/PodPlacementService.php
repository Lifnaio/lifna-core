<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * Chooses the Pod a new environment should run on: the customer's own server for a dedicated site,
 * otherwise Lifna's shared Pods by the roles operators gave them. Returns null when no Pod fits,
 * so the environment stays on Core's own host.
 */
class PodPlacementService
{
    public function __construct(private readonly PodSiteProvisioningService $pods) {}

    /**
     * Why a new site can't be created on this Core, or null when it can. A Core without Docker
     * (Laravel Cloud) can only host sites on Pods, and git-based sites need a Pod whose agent can
     * fetch repositories and run MariaDB.
     */
    public function newSiteRefusal(string $type, ?Server $dedicated = null): ?string
    {
        if ($dedicated instanceof Server && ! $dedicated->canHostNewSites()) {
            return "{$dedicated->name} isn't ready to host sites yet. Pick another server, or wait until it shows Active.";
        }
        $required = $this->pods->requiredCapabilities($type, $this->databaseDriverForNewSites($type, $dedicated));
        if ($dedicated instanceof Server) {
            return $dedicated->hasCapabilities($required)
                ? null
                : "{$dedicated->name} needs an agent update to host this site. Re-run the Pod installer on it, then try again.";
        }
        if (LocalDocker::enabled()) {
            return null;
        }
        if ($this->hasRoomForNewSites()) {
            return $this->hasRoomForNewSites($required)
                ? null
                : 'Shared hosting can\'t take sites from a git repository yet. Choose a dedicated server instead.';
        }

        return 'Shared hosting has no server ready for new sites yet. Choose a dedicated server, or ask an administrator to add a Pod on the Servers page.';
    }

    /** Whether the customer's dedicated server can take a new site of this type right now. */
    public function serverCanHost(Server $server, string $type): bool
    {
        return $this->newSiteRefusal($type, $server) === null;
    }

    /**
     * Starters on a Pod (any dedicated server, or every site on a Core without Docker) stay on
     * SQLite, which the Pod scaffolds without a sidecar. Existing projects get MariaDB, because
     * their code and database dumps assume MySQL.
     */
    public function databaseDriverForNewSites(string $type = 'new', ?Server $dedicated = null): string
    {
        $onPod = $dedicated instanceof Server || ! LocalDocker::enabled();

        return $type === 'new' && $onPod ? 'sqlite' : 'mariadb';
    }

    /** @param  list<string>  $capabilities  needed beyond creating environments */
    public function hasRoomForNewSites(array $capabilities = []): bool
    {
        return config('lifna.pod.enabled')
            && Server::where('provider', '!=', 'local')
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->whereNull('user_id')
                ->whereNull('agency_id')
                ->whereIn('pool', ['production', 'shared'])
                ->get()
                ->contains(fn (Server $server): bool => $server->canHostNewSites() && $server->hasCapabilities($capabilities));
    }

    public function choose(Environment $env): ?Server
    {
        $site = $env->site;
        if (! config('lifna.pod.enabled') || ! $site instanceof Site || $this->pods->unsupportedSiteReason($site) !== null) {
            return null;
        }

        // A dedicated site lives only on the server its owner picked, never on the shared pool.
        if ($site->isDedicated()) {
            $server = $site->server;

            return $server instanceof Server && $server->canHostNewSites() && $server->acceptsSite($site)
                && $server->hasCapabilities($this->pods->requiredCapabilitiesFor($site)) ? $server : null;
        }

        $pools = $env->type === 'production' ? ['production', 'shared'] : ['preview', 'shared'];
        /** @var Collection<int, Server> $candidates */
        $candidates = Server::where('provider', '!=', 'local')
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereIn('pool', $pools)
            ->whereNull('user_id')
            ->whereNull('agency_id')
            ->withCount('environments')
            ->get()
            ->filter(fn (Server $server): bool => $server->canHostNewSites()
                && $server->hasCapabilities($this->pods->requiredCapabilitiesFor($site)));

        // The role made for this kind of environment comes first, then whichever has the fewest
        // environments and the most free memory.
        return $candidates->sortBy([
            fn (Server $a, Server $b): int => ($a->pool === 'shared') <=> ($b->pool === 'shared'),
            fn (Server $a, Server $b): int => $a->environments_count <=> $b->environments_count,
            fn (Server $a, Server $b): int => ($a->usagePercent('memory') ?? 100) <=> ($b->usagePercent('memory') ?? 100),
        ])->first();
    }
}
