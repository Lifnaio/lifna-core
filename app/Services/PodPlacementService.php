<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * Chooses the Pod a new environment should run on: the customer's own servers for a dedicated site,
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
        if ($dedicated instanceof Server && ! $dedicated->takesLiveSites()) {
            return "{$dedicated->name} is kept for previews and staging. Pick another server for the live site, or add one.";
        }
        if ($dedicated instanceof Server && ! $dedicated->canHostNewSites()) {
            return "{$dedicated->name} isn't ready to host sites yet. Pick another server, or wait until it shows Online.";
        }
        $required = $this->pods->requiredCapabilities($type, $this->databaseDriverForNewSites($type, $dedicated));
        if ($dedicated instanceof Server) {
            return $dedicated->hasCapabilities($required)
                ? null
                : "{$dedicated->name} needs an agent update to host this site. Re-run the Pod installer on it, then try again.";
        }
        if (! $this->needsOwnServer()) {
            return null;
        }

        return 'New sites run on a server of your own. Pick one of your servers, or add one first.';
    }

    /**
     * Whether every new site runs on a server of its owner's. Only an install that keeps its sites on Core's own
     * Docker host, with no Pods, works without one. The pooled servers keep the sites already on them.
     */
    public function needsOwnServer(): bool
    {
        return config('lifna.pod.enabled') || ! LocalDocker::enabled();
    }

    /** The domain a new site's own address lives under. The same choice as Site::siteDomain(), before the site exists. */
    public function newSiteDomain(): string
    {
        $podDomain = config('lifna.pod.domain');

        return $this->needsOwnServer() && is_string($podDomain) && $podDomain !== '' ? $podDomain : config()->string('lifna.domain');
    }

    /** Whether the customer's dedicated server can take a new site of this type right now. */
    public function serverCanHost(Server $server, string $type): bool
    {
        return $this->newSiteRefusal($type, $server) === null;
    }

    // Lifna runs every site on MariaDB; SQLite was a trial it decided against.
    public function databaseDriverForNewSites(string $type = 'new', ?Server $dedicated = null): string
    {
        return 'mariadb';
    }

    public function choose(Environment $env): ?Server
    {
        $site = $env->site;
        if (! config('lifna.pod.enabled') || ! $site instanceof Site || $this->pods->unsupportedSiteReason($site) !== null) {
            return null;
        }

        // A dedicated site lives only on the servers its owner picked, never on the shared pool. A staging server that
        // isn't ready is not swapped for the live one: keeping test copies off that is why it was chosen.
        if ($site->isDedicated()) {
            $server = $env->type === 'production' ? $site->server : ($site->stagingServer ?? $site->server);

            return $server instanceof Server && $server->canHostNewSites() && $server->acceptsSite($site)
                && $server->hasCapabilities($this->pods->requiredCapabilitiesFor($site)) ? $server : null;
        }

        $pools = $env->type === 'production' ? ['production', 'shared'] : ['preview', 'shared'];
        /** @var Collection<int, Server> $candidates */
        $candidates = Server::where('provider', '!=', 'local')
            ->where('status', 'active')
            ->whereNull('revoked_at')
            // Pooled servers handed to the account that owns the sites on them keep taking that account's
            // new environments, whatever role they had in the pool: an owner with one server has nowhere
            // else for a preview or a security update to go.
            ->where(fn ($query) => $query->where(fn ($pooled) => $pooled->whereNull('user_id')->whereNull('agency_id')->whereIn('pool', $pools))
                ->orWhere('user_id', $site->user_id))
            ->withCount('environments')
            ->get()
            ->filter(fn (Server $server): bool => $server->canHostNewSites()
                && $server->hasCapabilities($this->pods->requiredCapabilitiesFor($site)));

        // The role made for this kind of environment comes first, then whichever has the fewest
        // environments and the most free memory.
        return $candidates->sortBy([
            fn (Server $a, Server $b): int => in_array($b->pool, $pools, true) <=> in_array($a->pool, $pools, true),
            fn (Server $a, Server $b): int => ($a->pool === 'shared') <=> ($b->pool === 'shared'),
            fn (Server $a, Server $b): int => $a->environments_count <=> $b->environments_count,
            fn (Server $a, Server $b): int => ($a->usagePercent('memory') ?? 100) <=> ($b->usagePercent('memory') ?? 100),
        ])->first();
    }
}
