<?php

namespace App\Models;

use App\Enums\LocalConnectionState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int|null $site_id
 * @property int|null $environment_id
 * @property string $name
 * @property list<string>|null $abilities
 * @property string|null $failure_reason
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $verified_at
 * @property \Illuminate\Support\Carbon|null $failed_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property-read User|null $user
 */
class LocalAccessToken extends Model
{
    protected $fillable = [
        'user_id',
        'site_id',
        'environment_id',
        'name',
        'token_hash',
        'abilities',
        'last_used_at',
        'verified_at',
        'failed_at',
        'failure_reason',
        'expires_at',
        'revoked_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'last_used_at' => 'datetime',
            'verified_at' => 'datetime',
            'failed_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** What is known about the project holding this token. Making a token is not a connection; signing in with it is. */
    public function connectionState(): LocalConnectionState
    {
        return match (true) {
            $this->revoked_at !== null => LocalConnectionState::Revoked,
            $this->expires_at?->isPast() === true => LocalConnectionState::Expired,
            $this->failed_at !== null => LocalConnectionState::Failed,
            $this->verified_at !== null => LocalConnectionState::Verified,
            default => LocalConnectionState::Unverified,
        };
    }

    public function allows(string $ability): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        $abilities = $this->abilities ?? [];

        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }
}
