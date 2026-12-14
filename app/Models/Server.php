<?php

declare(strict_types=1);

namespace App\Models;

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
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
class Server extends Model
{
    /** @use HasFactory<\Database\Factories\ServerFactory> */
    use HasFactory;

    public const LOCAL_SLUG = 'local';

    public const POOLS = ['production', 'preview', 'build', 'shared', 'dedicated'];

    public const PROVIDERS = ['local', 'manual', 'hetzner'];

    public const STATUSES = ['pending', 'active', 'degraded', 'offline', 'revoked'];

    protected $fillable = [
        'name', 'slug', 'pool', 'provider', 'status', 'agency_id',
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

    /** @return HasMany<Environment, $this> */
    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class);
    }

    /** @return BelongsTo<Agency, $this> */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }
}
