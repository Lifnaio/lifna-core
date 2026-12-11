<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class McpGrant extends Model
{
    public const SCOPE_READ = 'mcp:read';

    public const SCOPE_WRITE = 'mcp:write';

    public const SCOPE_EXEC = 'mcp:exec';

    public const SCOPES = [self::SCOPE_READ, self::SCOPE_WRITE, self::SCOPE_EXEC];

    protected $fillable = [
        'user_id',
        'mcp_client_id',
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
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(McpClient::class, 'mcp_client_id');
    }

    public function toolCalls(): HasMany
    {
        return $this->hasMany(McpToolCall::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->whereNull('code_hash')
            ->where('refresh_expires_at', '>', now());
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Owned and agency sites only, even for platform admins: an AI client should never
     * inherit the admin's reach over every tenant.
     */
    public function sitesQuery(): Builder
    {
        $user = $this->user;
        $agencyIds = $user instanceof User ? $user->agencies()->pluck('agencies.id') : collect();

        $query = Site::query()->where(
            fn (Builder $q) => $q->where('user_id', $this->user_id)->orWhereIn('agency_id', $agencyIds),
        );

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
        ];

        return implode(', ', array_map(fn (string $s): string => $labels[$s] ?? $s, $this->scopes ?? []));
    }
}
