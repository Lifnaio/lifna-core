<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\IncidentCategory;
use App\Enums\PilotTaskState;
use App\Enums\TeamRole;
use App\Models\Agency;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Demo\DemoMode;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Everything that needs this person now, from the same facts the site cards and Site status show. Only sites they can
 * change count, because an incident nobody here can act on is noise. Related problems become one incident.
 */
class IncidentFinder
{
    private const array BILLING_STATUSES = ['past_due', 'restricted', 'suspended', 'billing_required'];

    private const array FINISHED_BACKUPS = ['complete', 'failed'];

    /** @return list<Incident> */
    public function for(User $user): array
    {
        if ($user->isBlocked()) {
            return [];
        }

        $servers = $this->servers($user);
        $offline = $servers->filter(fn (Server $server): bool => $server->status === 'offline')->modelKeys();
        $sites = $this->sites($user)->get();

        return array_values([
            ...$this->serverIncidents($user, $servers),
            ...$this->siteIncidents($sites->whereIn('status', ['active', 'failed', 'billing_required']), $offline),
            ...$this->billing($user, $sites),
        ]);
    }

    /**
     * SitePolicy::update as a query, without the administrator's access to everyone's sites: an administrator is told
     * about the platform's servers, not about each customer's failed deployment.
     *
     * @return Builder<Site>
     */
    public function sites(User $user): Builder
    {
        $teams = TeamMembership::query()->where('user_id', $user->id)
            ->whereIn('role', array_filter(TeamRole::cases(), fn (TeamRole $role): bool => $role->canChangeSites()))->pluck('team_id');
        $agencies = $user->agencyMemberships()->whereIn('role', ['owner', 'admin'])->pluck('agency_id')
            ->merge($user->ownedAgency()->pluck('id'));

        return Site::query()
            ->with(['productionEnvironment', 'domains', 'currentUsage', 'team:id,name', 'agency:id,name'])
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $own) => $own->where('sites.user_id', $user->id)->whereNull('sites.team_id'))
                ->orWhereIn('sites.team_id', $teams)
                ->orWhereIn('sites.agency_id', $agencies));
    }

    /** @return Collection<int, Server> */
    private function servers(User $user): Collection
    {
        $query = $user->isAdmin() ? Server::query() : Server::ownedBy($user);

        return $query->where('provider', '!=', 'local')->whereNull('revoked_at')->whereNull('resizing_to')
            ->where(fn (Builder $state) => $state->where('status', 'offline')
                ->orWhere(fn (Builder $running) => $running->whereIn('status', ['active', 'degraded'])->whereNotNull('alerts')))
            ->get();
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return list<Incident>
     */
    private function serverIncidents(User $user, Collection $servers): array
    {
        $incidents = [];
        foreach ($servers as $server) {
            // Pod alerts already wait for memory to stay high, so a brief spike never reaches here.
            $alerts = (array) ($server->alerts ?? []);
            [$kind, $title, $detail] = match (true) {
                $server->status === 'offline' => ['offline', 'Server offline', 'It stopped checking in, so sites on it may be down.'],
                isset($alerts['disk']) => ['resources', 'Server running out of disk', 'Free some space or move to a bigger size.'],
                isset($alerts['memory']) => ['resources', 'Server running out of memory', 'Move some sites or choose a bigger size.'],
                default => [null, '', ''],
            };
            if ($kind === null) {
                continue;
            }

            $owned = $server->isOwnedBy($user);
            $incidents[] = new Incident("server:{$server->id}:{$kind}", IncidentCategory::Infrastructure, 'personal', $title, $detail,
                $server->name, $owned ? 'One of your servers' : 'A Lifna server',
                $owned ? route('servers.show', $server, false) : route('admin.servers', absolute: false));
        }

        return $incidents;
    }

    /**
     * @param  Collection<int, Site>  $sites
     * @param  array<int, int|string>  $offlineServers  servers this person is already told about
     * @return list<Incident>
     */
    private function siteIncidents(Collection $sites, array $offlineServers): array
    {
        if ($sites->isEmpty()) {
            return [];
        }

        $environments = $sites->map(fn (Site $site): mixed => $site->productionEnvironment)->filter(fn (mixed $env): bool => $env instanceof Environment)->pluck('id');
        $deployments = Deployment::query()->whereIn('environment_id', $environments)->where('created_at', $this->newest('deployments'))->orderBy('id')->get()->keyBy('environment_id');
        $backups = Backup::query()->whereIn('environment_id', $environments)->whereIn('status', self::FINISHED_BACKUPS)
            ->where('created_at', $this->newest('backups', self::FINISHED_BACKUPS))->orderBy('id')->get()->keyBy('environment_id');
        $deployed = Deployment::query()->whereIn('environment_id', $environments)->where('status', 'success')->distinct()->pluck('environment_id')->flip();
        $tasks = PilotTask::query()->with(['finding', 'findings'])->whereIn('site_id', $sites->modelKeys())
            ->whereIn('state', [PilotTaskState::ReadyForReview->value, PilotTaskState::NeedsReview->value])->get()
            ->filter(fn (PilotTask $task): bool => $task->isUrgent())->groupBy('site_id');

        $incidents = [];
        foreach ($sites as $site) {
            $production = $site->productionEnvironment;
            $production = $production instanceof Environment ? $production : null;
            $add = function (string $key, IncidentCategory $category, string $title, string $detail, string $url) use (&$incidents, $site): void {
                $incidents[] = new Incident($key, $category, $this->group($site), $title, $detail, $site->name, $this->anonymous($site), $url);
            };

            foreach ($tasks->get($site->id) ?? [] as $task) {
                $add("security:{$task->id}", IncidentCategory::Security, 'Urgent security update', 'It is ready for you to review.', route('security-updates.show', [$site->slug, $task], false));
            }

            $usage = $site->currentUsage;
            if (($usage instanceof UsageRecord && $usage->over_limit) || (int) $site->storage_alert_level >= 100) {
                $add("limits:{$site->id}", IncidentCategory::Limits, 'Site over its limit', 'It has gone past its storage or usage limit.', route('sites.usage', $site->slug, false));
            }

            if ($site->status === 'failed') {
                $add("setup:{$site->id}", IncidentCategory::Deployments, 'Site setup failed', 'Setting it up did not finish.', route('sites.show', $site->slug, false));

                continue;
            }
            // The server is the problem, and it is already in the list. Counting each of its sites again would bury it.
            if (! $production instanceof Environment) {
                continue;
            }
            if (in_array($production->server_id, $offlineServers, true)) {
                continue;
            }

            $deployment = $deployments->get($production->id);
            $broken = true;
            if ($deployment instanceof Deployment && $deployment->status === 'failed') {
                // A failed deployment also marks the environment unhealthy. That is one problem, not two.
                $add("deployment:{$deployment->id}", IncidentCategory::Deployments, 'Production deployment failed', 'The last deployment did not finish.', route('deployments.show', [$site->slug, $deployment->id], false));
            } elseif ($this->isDown($production, $deployed->has($production->id))) {
                $add("down:{$production->id}", IncidentCategory::Availability, 'Site not responding', 'Production did not answer its last health check.', route('sites.radar', [$site->slug, 'env' => $production->slug], false));
            } else {
                $broken = false;
            }

            $backup = $backups->get($production->id);
            if ($backup instanceof Backup && $site->status === 'active' && $deployed->has($production->id)) {
                $failed = $backup->status === 'failed';
                // Backups run nightly, so a day and a half without one means one was missed. Same rule as Site status.
                if ($failed || $backup->created_at?->lt(now()->subHours(36))) {
                    $add("backup:{$production->id}", IncidentCategory::Backups, $failed ? 'Backup failed' : 'Backup overdue',
                        $failed ? 'The last backup of Production did not finish.' : 'Production has not been backed up for more than a day.',
                        route('sites.backups', [$site->slug, 'env' => $production->slug], false));
                }
            }

            // The certificate check asks the site itself, so it also fails while the site is down.
            if (! $broken && $site->domains->contains(fn (SiteDomain $domain): bool => (bool) $domain->verified && $domain->ssl_status === 'failed')) {
                $add("certificate:{$site->id}", IncidentCategory::Certificates, 'SSL certificate problem', 'A certificate could not be issued or renewed.', route('sites.domains', $site->slug, false));
            }
        }

        return $incidents;
    }

    /**
     * One incident however many sites it touches: it is one card to update.
     *
     * @param  Collection<int, Site>  $sites
     * @return list<Incident>
     */
    private function billing(User $user, Collection $sites): array
    {
        $owing = $sites->filter(fn (Site $site): bool => $site->user_id === $user->id
            && (in_array($site->billing_status, self::BILLING_STATUSES, true) || $site->status === 'billing_required'));
        if ($owing->isEmpty()) {
            return [];
        }

        return [new Incident("billing:{$user->id}", IncidentCategory::Billing, 'personal', 'Billing needs attention', 'Check your payment details to keep it running.',
            $owing->count() === 1 ? $owing->firstOrFail()->name : $owing->count() . ' sites',
            $owing->count() === 1 ? 'One of your sites' : 'Some of your sites', route('workspace.billing', absolute: false))];
    }

    private function isDown(Environment $production, bool $everDeployed): bool
    {
        if ($production->health_ok || $production->last_health_check_at === null || ! in_array($production->status, ['active', 'failed'], true)) {
            return false;
        }
        if (! $everDeployed && $production->drupal_installed_at === null) {
            return false;
        }
        // An hour-old result says nothing about now. Demo data is never re-checked.
        if (DemoMode::enabled()) {
            return true;
        }

        return Carbon::parse($production->last_health_check_at)->gt(now()->subHour());
    }

    private function group(Site $site): string
    {
        return match (true) {
            $site->team_id !== null => "team-{$site->team_id}",
            $site->agency_id !== null => "agency-{$site->agency_id}",
            default => 'personal',
        };
    }

    private function anonymous(Site $site): string
    {
        $owner = $site->team_id !== null ? $site->team : ($site->agency_id !== null ? $site->agency : null);

        return $owner instanceof Team || $owner instanceof Agency ? "A site in {$owner->name}" : 'One of your sites';
    }

    /**
     * When each environment's newest row was made, as a subquery. Two in the same second are settled by the higher id.
     *
     * @param  list<string>|null  $statuses
     */
    private function newest(string $table, ?array $statuses = null): Closure
    {
        return function (QueryBuilder $query) use ($table, $statuses): void {
            $query->selectRaw('max(newest.created_at)')->from("{$table} as newest")->whereColumn('newest.environment_id', "{$table}.environment_id");
            if ($statuses !== null) {
                $query->whereIn('newest.status', $statuses);
            }
        };
    }
}
