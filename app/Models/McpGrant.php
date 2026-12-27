<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property int $mcp_client_id
 * @property int|null $team_id
 * @property list<string> $scopes
 * @property list<int>|null $site_ids
 * @property bool $allow_production
 * @property string|null $code_hash
 * @property string|null $code_challenge
 * @property string|null $redirect_uri
 * @property \Illuminate\Support\Carbon|null $code_expires_at
 * @property string|null $access_token_hash
 * @property \Illuminate\Support\Carbon|null $access_expires_at
 * @property string|null $refresh_token_hash
 * @property string|null $previous_refresh_token_hash
 * @property \Illuminate\Support\Carbon|null $refresh_expires_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property int|null $expiry_warned_days
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property-read User|null $user
 * @property-read McpClient|null $client
 * @property-read Team|null $team
 */
class McpGrant extends Model
{
    public const SCOPE_READ = 'mcp:read';

    public const SCOPE_WRITE = 'mcp:write';

    public const SCOPE_EXEC = 'mcp:exec';

    /** Preview Pilot's own pull requests and start those previews again. Never deploys or touches production. */
    public const SCOPE_PREVIEWS = 'mcp:previews';

    public const SCOPES = [self::SCOPE_READ, self::SCOPE_WRITE, self::SCOPE_EXEC, self::SCOPE_PREVIEWS];

    protected $fillable = [
        'user_id',
        'mcp_client_id',
        'team_id',
        'scopes',
        'site_ids',
        'allow_production',
        'code_hash',
        'code_challenge',
        'redirect_uri',
        'code_expires_at',
        'access_token_hash',
        'access_expires_at',
        'refresh_token_hash',
        'previous_refresh_token_hash',
        'refresh_expires_at',
        'expires_at',
        'expiry_warned_days',
        'last_used_at',
        'revoked_at',
    ];

    protected $hidden = [
        'code_hash',
        'code_challenge',
        'access_token_hash',
        'refresh_token_hash',
        'previous_refresh_token_hash',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'site_ids' => 'array',
            'allow_production' => 'boolean',
            'code_expires_at' => 'datetime',
            'access_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'expires_at' => 'datetime',
            'expiry_warned_days' => 'integer',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<McpClient, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(McpClient::class, 'mcp_client_id');
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return HasMany<McpToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(McpToolCall::class);
    }

    /**
     * @param  Builder<McpGrant>  $query
     * @return Builder<McpGrant>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->whereNull('code_hash')
            ->where('refresh_expires_at', '>', now())
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Owned and agency sites only, even for platform admins: an AI client should never
     * inherit the admin's reach over every tenant. A team grant reaches that team's sites
     * for as long as the person stays in the team.
     *
     * @return Builder<Site>
     */
    public function sitesQuery(): Builder
    {
        $user = $this->user;
        $teamIds = $user instanceof User ? $user->teams()->pluck('teams.id') : collect();

        if ($this->team_id !== null) {
            return Site::query()->where('team_id', $teamIds->contains($this->team_id) ? $this->team_id : 0);
        }

        $agencyIds = $user instanceof User ? $user->agencies()->pluck('agencies.id') : collect();

        $query = Site::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $own) => $own->where('user_id', $this->user_id)
                ->where(fn (Builder $t) => $t->whereNull('team_id')->orWhereIn('team_id', $teamIds)))
            ->orWhereIn('agency_id', $agencyIds));

        if (is_array($this->site_ids)) {
            $query->whereIn('id', $this->site_ids);
        }

        return $query;
    }

    public function scopeLabel(): string
    {
        $labels = [
            self::SCOPE_READ => 'read',
            self::SCOPE_WRITE => 'deploy & maintain',
            self::SCOPE_EXEC => 'run Drush',
            self::SCOPE_PREVIEWS => 'preview its pull requests',
        ];

        return implode(', ', array_map(fn (string $s): string => array_key_exists($s, $labels) ? $labels[$s] : $s, $this->scopes));
    }
}
