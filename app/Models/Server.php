<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TeamRole;
use App\Enums\WorkspaceBillingState;
use App\Services\Billing\ServerBillingService;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A host that runs tenant workloads: the control plane's own Docker host, or a Pod server.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $pool
 * @property string $provider
 * @property \Illuminate\Support\Carbon|null $ordered_at
 * @property int|null $monthly_price_pence
 * @property int|null $monthly_cost_minor
 * @property string|null $cost_currency
 * @property bool|null $cover_enabled
 * @property int|null $cover_partner_cost_pence
 * @property string|null $provider_server_id
 * @property string|null $provider_location
 * @property string|null $provider_server_type
 * @property string|null $public_ipv4
 * @property string|null $public_ipv6
 * @property string $status
 * @property int|null $agency_id
 * @property int|null $workspace_id
 * @property array<string, mixed>|null $capabilities
 * @property array<string, mixed>|null $capacity
 * @property string|null $pod_public_key
 * @property string|null $pod_version
 * @property array{version: string, from?: string, status: string, error?: string, finished_at: int}|null $agent_upgrade
 * @property bool $reboot_required
 * @property \Illuminate\Support\Carbon|null $last_heartbeat_at
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property string|null $resizing_to
 * @property \Illuminate\Support\Carbon|null $resize_started_at
 * @property \Illuminate\Support\Carbon|null $last_resized_at
 * @property string|null $resize_error
 * @property bool $autoscale_enabled
 * @property string|null $autoscale_max_server_type
 * @property int $autoscale_window_hour
 */
class Server extends Model
{
    /** @use HasFactory<\Database\Factories\ServerFactory> */
    use HasFactory;

    public const LOCAL_SLUG = 'local';

    public const POOLS = ['production', 'preview', 'build', 'shared', 'dedicated'];

    public const PROVIDERS = ['local', 'manual', 'hetzner', 'digitalocean', 'ovhcloud'];

    public const STATUSES = ['pending', 'active', 'degraded', 'offline', 'revoked'];

    // The roles an operator picks when adding a Pod; placement matches environments to them.
    public const ROLES = [
        'production' => 'Production only',
        'preview' => 'Previews and staging',
        'shared' => 'Any environment',
    ];

    protected $fillable = [
        'name', 'slug', 'pool', 'provider', 'ordered_at', 'monthly_price_pence', 'monthly_cost_minor', 'cost_currency', 'cover_enabled', 'cover_partner_cost_pence', 'status', 'agency_id', 'user_id', 'workspace_id', 'own_cost_pence',
        'provider_server_id', 'provider_location', 'provider_server_type', 'public_ipv4', 'public_ipv6',
        'capabilities', 'capacity', 'pod_public_key', 'pod_version', 'agent_upgrade', 'reboot_required', 'alerts', 'ssh_host_key',
        'last_heartbeat_at', 'revoked_at',
        'resizing_to', 'resize_started_at', 'last_resized_at', 'resize_error',
        'autoscale_enabled', 'autoscale_max_server_type', 'autoscale_window_hour',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'capacity' => 'array',
            'agent_upgrade' => 'array',
            'alerts' => 'array',
            'reboot_required' => 'boolean',
            'ordered_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'revoked_at' => 'datetime',
            'resize_started_at' => 'datetime',
            'last_resized_at' => 'datetime',
            'autoscale_enabled' => 'boolean',
            'autoscale_window_hour' => 'integer',
            'monthly_cost_minor' => 'integer',
            'own_cost_pence' => 'integer',
            'cover_enabled' => 'boolean',
            'cover_partner_cost_pence' => 'integer',
        ];
    }

    /** One transaction, so the plan's last free place can't be taken twice between the check and the write. */
    #[\Override]
    public function save(array $options = []): bool
    {
        return DB::transaction(fn (): bool => parent::save($options));
    }

    #[\Override]
    protected static function booted(): void
    {
        static::saving(function (self $server): void {
            if ($server->workspace_id === null && $server->isCustomerOwned()) {
                $owner = $server->user_id ?? Agency::whereKey($server->agency_id)->value('owner_id');
                $server->workspace_id = $owner !== null ? Workspace::firstOrCreate(['user_id' => $owner])->id : null;
            }
            $hadPlace = $server->exists && $server->getOriginal('workspace_id') === $server->workspace_id
                && $server->getOriginal('status') !== 'revoked' && $server->getOriginal('revoked_at') === null;
            if ($server->workspace_id !== null && WorkspaceBilling::holdsPlace($server) && ! $hadPlace) {
                app(WorkspaceBilling::class)->claimServer($server->workspace_id);
            }
        });
        static::saved(fn (self $server) => app(ServerBillingService::class)->sync($server));
        static::deleting(fn (self $server) => app(ServerBillingService::class)->stop($server));
    }

    public static function local(): self
    {
        return self::firstOrCreate(
            ['slug' => self::LOCAL_SLUG],
            ['name' => 'Control plane host', 'pool' => 'shared', 'provider' => 'local', 'status' => 'active'],
        );
    }

    public function isLocal(): bool
    {
        return $this->provider === 'local';
    }

    public function isRevoked(): bool
    {
        return $this->status === 'revoked' || $this->revoked_at !== null;
    }

    /** A customer's own server, which only ever runs that customer's sites. */
    public function isCustomerOwned(): bool
    {
        return $this->user_id !== null || $this->agency_id !== null;
    }

    /** @param  list<string>  $capabilities */
    public function hasCapabilities(array $capabilities): bool
    {
        $offered = array_filter($this->capabilities ?? [], is_string(...));

        return array_diff($capabilities, $offered) === [];
    }

    /** A dedicated server a customer ordered that an operator hasn't created at the provider yet. */
    /**
     * @param  Builder<Server>  $query
     * @return Builder<Server>
     */
    public function scopeAwaitingApproval(Builder $query): Builder
    {
        return $query->whereNotNull('ordered_at')->whereNull('provider_server_id')->where('status', 'pending');
    }

    public function isAwaitingApproval(): bool
    {
        return $this->ordered_at !== null && $this->provider_server_id === null && $this->status === 'pending';
    }

    /** Whether removing it deletes the machine at its provider. Cancelling an order or disconnecting someone's own machine doesn't. */
    public function isDeletedWithProvider(): bool
    {
        return $this->provider !== 'manual' && ! $this->isAwaitingApproval();
    }

    public function isResizing(): bool
    {
        return $this->resizing_to !== null;
    }

    /** A server Lifna rents from a provider can be moved to another size through the provider's API. */
    public function canResize(): bool
    {
        return in_array($this->provider, ['hetzner', 'digitalocean', 'ovhcloud'], true)
            && $this->provider_server_id !== null
            && in_array($this->status, ['active', 'degraded'], true)
            && ! $this->isRevoked()
            && ! $this->isResizing();
    }

    /** Ready to take new environments: enrolled, healthy and able to create them. */
    public function canHostNewSites(): bool
    {
        return $this->status === 'active' && ! $this->isRevoked() && ! $this->isLocal() && ! $this->isResizing()
            && in_array('environment.ensure@1', $this->capabilities ?? [], true);
    }

    /** A server kept for previews and staging takes copies of a site, never a new site's live copy. */
    public function takesLiveSites(): bool
    {
        return ! in_array($this->pool, ['preview', 'build'], true);
    }

    /** Staging, previews and updates can go on any server except one kept for live sites or for builds. */
    public function takesTestCopies(): bool
    {
        return ! $this->isLocal() && ! in_array($this->pool, ['production', 'build'], true);
    }

    /** Why this server can't take a new site yet, in words for its owner; null when it can. */
    public function newSiteBlocker(): ?string
    {
        return match (true) {
            $this->canHostNewSites() => null,
            $this->isAwaitingApproval() => 'Lifna is confirming your order. You can pick it once it shows Online.',
            $this->isResizing() => 'Being resized. It takes new sites again once that finishes.',
            $this->status === 'pending' => 'Being set up. It can take new sites once it shows Online, usually within a few minutes.',
            $this->status === 'active' => 'Updating its Pod agent. It can take new sites once the update finishes.',
            default => 'Not reachable right now, so it can\'t take new sites.',
        };
    }

    public function providerLabel(): string
    {
        return match ($this->provider) {
            'manual' => 'Own server',
            'digitalocean' => 'DigitalOcean',
            'hetzner' => 'Hetzner',
            'ovhcloud' => 'OVHcloud',
            default => ucfirst($this->provider),
        };
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->isAwaitingApproval() => 'Ordered',
            $this->isResizing() => 'Resizing',
            $this->status === 'pending' => $this->provider === 'manual' ? 'Waiting for install' : 'Creating',
            $this->status === 'active' => 'Online',
            default => ucfirst($this->status),
        };
    }

    /** Installed updates are waiting for a restart. Separate from the status: the server is still online and takes new sites. */
    public function needsRestart(): bool
    {
        return $this->reboot_required && $this->status === 'active' && ! $this->isResizing() && ! $this->isAwaitingApproval();
    }

    public function statusTone(): string
    {
        if ($this->isResizing()) {
            return 'info';
        }

        return match ($this->status) {
            'active' => 'success',
            'degraded' => 'warning',
            'offline' => 'danger',
            default => 'info',
        };
    }

    /** A server in a team's workspace belongs to the team, whoever added it. */
    public function team(): ?Team
    {
        return $this->workspace?->team;
    }

    public function acceptsSite(Site $site): bool
    {
        if ($this->workspace?->team_id !== null) {
            return $site->team_id === $this->workspace->team_id;
        }
        if ($this->user_id !== null) {
            return $site->user_id === $this->user_id;
        }
        if ($this->agency_id !== null) {
            return $site->agency_id === $this->agency_id;
        }

        return true;
    }

    public function isOwnedBy(User $user): bool
    {
        $team = $this->team();
        if ($team instanceof Team) {
            return $team->roleOf($user)?->canManageMembers() === true;
        }

        return $this->user_id === $user->id
            || ($this->agency_id !== null && $this->agency_id === $user->ownedAgency?->id);
    }

    /** Everyone in a team sees its servers; only owners and admins change them. */
    public function isVisibleTo(User $user): bool
    {
        if ($this->isOwnedBy($user)) {
            return true;
        }

        return $this->team()?->hasMember($user) === true;
    }

    /**
     * @param  Builder<Server>  $query
     * @return Builder<Server>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        $agencyId = $user->ownedAgency?->id;

        $teamWorkspaces = Workspace::query()->whereNotNull('team_id')->select('id');
        $managed = Workspace::query()->whereIn('team_id', $user->teams()->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])->select('teams.id'))->select('id');

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $own) => $own
                ->where(fn (Builder $by) => $by->where('user_id', $user->id)->when($agencyId !== null, fn (Builder $inner) => $inner->orWhere('agency_id', $agencyId)))
                ->where(fn (Builder $personal) => $personal->whereNull('workspace_id')->orWhereNotIn('workspace_id', $teamWorkspaces)))
            ->orWhereIn('workspace_id', $managed));
    }

    /**
     * Servers a new site in this workspace can go on: the workspace's own, and the person's personal ones, which could
     * always run their team sites. A team on a plan only keeps the personal servers already running its sites.
     *
     * @param  Builder<Server>  $query
     * @return Builder<Server>
     */
    public function scopeUsableIn(Builder $query, Workspace $workspace, User $user): Builder
    {
        $teamWorkspaces = Workspace::query()->whereNotNull('team_id')->select('id');
        $onlyInUse = $workspace->team_id !== null && app(WorkspaceBilling::class)->state($workspace) !== WorkspaceBillingState::NotApplied;

        return $query->where('status', '!=', 'revoked')->where(fn (Builder $q) => $q
            ->where('workspace_id', $workspace->id)
            ->orWhere(fn (Builder $own) => $own->where('user_id', $user->id)
                ->when($onlyInUse, fn (Builder $used) => $used->whereHas('environments', fn (Builder $environment) => $environment->whereHas('site', fn (Builder $site) => $site->where('team_id', $workspace->team_id))))
                ->where(fn (Builder $personal) => $personal->whereNull('workspace_id')->orWhereNotIn('workspace_id', $teamWorkspaces))));
    }

    /** Lifna names every server after its role, e.g. "shared-3"; nobody picks or edits the name. */
    public const ROLE_NAMES = [
        'production' => 'production',
        'preview' => 'previews',
        'shared' => 'shared',
    ];

    public const CUSTOMER_NAME = 'server';

    /**
     * The next free "{prefix}-N" among live servers, counting up from the highest so a removed Pod's name isn't reused.
     *
     * @param  Builder<Server>|null  $among
     */
    public static function suggestName(string $prefix, ?Builder $among = null): string
    {
        // Older servers were named "Shared 2"; count those too so a new name never repeats one.
        $pattern = '/^' . preg_quote($prefix, '/') . '[ -](\d+)$/i';
        $highest = 0;
        foreach (($among ?? self::query())->where('status', '!=', 'revoked')->get(['name']) as $server) {
            if (preg_match($pattern, trim($server->name), $m) === 1) {
                $highest = max($highest, (int) $m[1]);
            }
        }

        return $prefix . '-' . ($highest + 1);
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->pool] ?? ucfirst($this->pool);
    }

    /** Share of a resource in use from the last heartbeat, 0–100, or null before the first one. */
    public function usagePercent(string $resource): ?int
    {
        $total = $this->capacity[$resource . '_bytes'] ?? null;
        $used = $this->capacity[$resource . '_used_bytes'] ?? null;
        if (! is_numeric($total) || ! is_numeric($used) || (float) $total <= 0) {
            return null;
        }

        return (int) round(min(100, max(0, (float) $used / (float) $total * 100)));
    }

    /** What the machine has, as the agent last reported it: "4 cores", "64 GB". Null while it is not known. */
    public function capacityLabel(string $resource): ?string
    {
        $total = $this->capacity[$resource === 'cpu' ? 'cpu_cores' : $resource . '_bytes'] ?? null;
        if (! is_numeric($total) || (float) $total <= 0) {
            return null;
        }

        return $resource === 'cpu' ? $total . ' ' . str('core')->plural((int) $total) : round((float) $total / 1024 ** 3) . ' GB';
    }

    /** Memory and disk use for the servers list, leaving out whatever the agent hasn't reported yet. */
    public function usageSummary(): ?string
    {
        $parts = array_filter([
            'Memory' => $this->usagePercent('memory'),
            'Disk' => $this->usagePercent('disk'),
        ], fn (?int $percent): bool => $percent !== null);

        return $parts === [] ? null : implode(' · ', array_map(fn (string $label, int $percent): string => "{$label} {$percent}%", array_keys($parts), $parts));
    }

    /** @return HasMany<ServerUsageSample, $this> */
    public function usageSamples(): HasMany
    {
        return $this->hasMany(ServerUsageSample::class);
    }

    // The provider keeps charging while a server is offline, so only an unbuilt or revoked server stops billing.
    public function isBillable(): bool
    {
        return $this->user_id !== null && $this->monthly_cost_minor !== null
            && $this->provider_server_id !== null && ! $this->isRevoked();
    }

    // A customer's own server is paid at their provider; Lifna only lists the cost to work out its fee.
    public function costIsPassedThrough(): bool
    {
        return $this->provider !== 'manual';
    }

    /** @return HasMany<ServerBillingPeriod, $this> */
    public function billingPeriods(): HasMany
    {
        return $this->hasMany(ServerBillingPeriod::class);
    }

    /** @return HasMany<ServerSizeSchedule, $this> */
    public function sizeSchedules(): HasMany
    {
        return $this->hasMany(ServerSizeSchedule::class);
    }

    /** @return HasMany<Environment, $this> */
    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Agency, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }
}
