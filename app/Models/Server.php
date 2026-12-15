<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
 * @property string|null $provider_server_id
 * @property string|null $provider_location
 * @property string|null $provider_server_type
 * @property string|null $public_ipv4
 * @property string|null $public_ipv6
 * @property string $status
 * @property int|null $agency_id
 * @property array<string, mixed>|null $capabilities
 * @property array<string, mixed>|null $capacity
 * @property string|null $pod_public_key
 * @property string|null $pod_version
 * @property \Illuminate\Support\Carbon|null $last_heartbeat_at
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
class Server extends Model
{
    /** @use HasFactory<\Database\Factories\ServerFactory> */
    use HasFactory;

    public const LOCAL_SLUG = 'local';

    public const POOLS = ['production', 'preview', 'build', 'shared', 'dedicated'];

    public const PROVIDERS = ['local', 'manual', 'hetzner', 'digitalocean'];

    public const STATUSES = ['pending', 'active', 'degraded', 'offline', 'revoked'];

    // The roles an operator picks when adding a Pod; placement matches environments to them.
    public const ROLES = [
        'production' => 'Production only',
        'preview' => 'Previews and staging',
        'shared' => 'Any environment',
    ];

    protected $fillable = [
        'name', 'slug', 'pool', 'provider', 'ordered_at', 'monthly_price_pence', 'status', 'agency_id', 'user_id',
        'provider_server_id', 'provider_location', 'provider_server_type', 'public_ipv4', 'public_ipv6',
        'capabilities', 'capacity', 'pod_public_key', 'pod_version',
        'last_heartbeat_at', 'revoked_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'capacity' => 'array',
            'ordered_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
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
    public function isAwaitingApproval(): bool
    {
        return $this->ordered_at !== null && $this->provider_server_id === null && $this->status === 'pending';
    }

    /** Ready to take new environments: enrolled, healthy and able to create them. */
    public function canHostNewSites(): bool
    {
        return $this->status === 'active' && ! $this->isRevoked() && ! $this->isLocal()
            && in_array('environment.ensure@1', $this->capabilities ?? [], true);
    }

    public function providerLabel(): string
    {
        return match ($this->provider) {
            'manual' => 'Own server',
            'digitalocean' => 'DigitalOcean',
            'hetzner' => 'Hetzner',
            default => ucfirst($this->provider),
        };
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->isAwaitingApproval() => 'Ordered',
            $this->status === 'pending' => $this->provider === 'manual' ? 'Waiting for install' : 'Creating',
            default => ucfirst($this->status),
        };
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            'active' => 'success',
            'degraded' => 'warning',
            'offline' => 'danger',
            default => 'info',
        };
    }

    public function acceptsSite(Site $site): bool
    {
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
        return $this->user_id === $user->id
            || ($this->agency_id !== null && $this->agency_id === $user->ownedAgency?->id);
    }

    /**
     * @param  Builder<Server>  $query
     * @return Builder<Server>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        $agencyId = $user->ownedAgency?->id;

        return $query->where(fn (Builder $q) => $q->where('user_id', $user->id)
            ->when($agencyId !== null, fn (Builder $inner) => $inner->orWhere('agency_id', $agencyId)));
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

    /** @return BelongsTo<Agency, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }
}
