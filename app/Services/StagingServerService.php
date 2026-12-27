<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/**
 * Keeps a site's staging, preview and update environments on a different server of its owner's from the live site.
 * Without a staging server chosen, everything shares the live site's server.
 */
class StagingServerService
{
    public function __construct(
        private readonly PodSiteProvisioningService $pods,
        private readonly EnvironmentMoveService $moves,
        private readonly ActionRecorder $actions,
    ) {}

    /**
     * The servers this person could keep the site's test copies on, ready or not.
     *
     * @return Collection<int, Server>
     */
    public function choices(Site $site, User $user): Collection
    {
        if (! $site->isDedicated()) {
            return new Collection;
        }
        $workspace = $site->team !== null ? Workspace::forTeam($site->team) : Workspace::forUser($site->user instanceof User ? $site->user : $user);

        return Server::usableIn($workspace, $user)->whereKeyNot($site->server_id)->orderBy('name')->get()
            ->filter(fn (Server $server): bool => $server->takesTestCopies() && $server->acceptsSite($site))->values();
    }

    /** Why this server can't take a site's test copies yet, or null when it can. */
    public function refusal(Server $server, string $type): ?string
    {
        return match (true) {
            ! $server->takesTestCopies() => "{$server->name} is kept for live sites. Pick another server for staging.",
            ! $server->canHostNewSites() => "{$server->name} isn't ready to host sites yet. Pick another server for staging, or wait until it shows Online.",
            ! $server->hasCapabilities($this->pods->requiredCapabilities($type, 'mariadb')) => "{$server->name} needs an agent update before it can run this site's staging.",
            default => null,
        };
    }

    /**
     * Changes where new test copies go and, when asked, starts moving the ones that already exist.
     *
     * @return array{moving: list<string>, staying: array<string, string>} environment names, and why each one that stays does
     */
    public function change(Site $site, ?Server $server, User $user, bool $moveExisting): array
    {
        if ($server instanceof Server) {
            if (! $this->choices($site, $user)->contains($server)) {
                throw new RuntimeException('Choose one of your other servers for staging.');
            }
            $refusal = $this->refusal($server, $site->type);
            if ($refusal !== null) {
                throw new RuntimeException($refusal);
            }
        }

        $site->update(['staging_server_id' => $server?->id]);
        $site->setRelation('stagingServer', $server);
        $target = $server ?? $site->server;
        $message = $server instanceof Server
            ? "Staging and previews now go on {$server->name}."
            : 'Staging and previews now go on the same server as the live site.';
        $this->actions->start('staging_server', $site, null, $user, $message)->succeed($message);

        $result = ['moving' => [], 'staying' => []];
        if (! $moveExisting || ! $target instanceof Server) {
            return $result;
        }
        foreach ($this->elsewhere($site)->get() as $env) {
            try {
                $this->moves->queue($env, $target, $user);
                $result['moving'][] = $env->name;
            } catch (RuntimeException $e) {
                $result['staying'][$env->name] = $e->getMessage();
            }
        }

        return $result;
    }

    /**
     * Test copies that aren't on the server they would be created on today. Update previews are left out: they last
     * for one update, and the next one is created in the right place.
     *
     * @return Builder<Environment>
     */
    public function elsewhere(Site $site): Builder
    {
        return Environment::query()->with(['site', 'server'])->where('site_id', $site->id)
            ->whereNotIn('type', ['production', 'update'])->whereNotNull('server_id')
            ->where('server_id', '!=', $site->staging_server_id ?? $site->server_id);
    }

    /** After sites or servers change hands, forgets staging servers their site may no longer use. */
    public function forgetUnusable(Server $server): void
    {
        Site::query()->whereNotNull('staging_server_id')
            ->where(fn (Builder $query) => $query->where('staging_server_id', $server->id)->orWhere('server_id', $server->id))
            ->with('stagingServer')->get()
            ->reject(fn (Site $site): bool => $site->stagingServer?->acceptsSite($site) === true)
            ->each(fn (Site $site) => $site->update(['staging_server_id' => null]));
    }
}
