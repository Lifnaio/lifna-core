<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A browser or installed app that gets one person's push notifications. The endpoint is a secret address, so it and its
 * keys are encrypted, and the hash is what they are looked up by.
 *
 * @property int $id
 * @property int $user_id
 * @property string $endpoint_hash
 * @property string $endpoint
 * @property string $public_key
 * @property string $auth_token
 * @property string $name
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $paused_at
 * @property \Illuminate\Support\Carbon|null $expired_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class PushDevice extends Model
{
    protected $fillable = ['user_id', 'endpoint_hash', 'endpoint', 'public_key', 'auth_token', 'name', 'last_used_at', 'paused_at', 'expired_at'];

    protected $hidden = ['endpoint', 'public_key', 'auth_token'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'endpoint' => 'encrypted',
            'public_key' => 'encrypted',
            'auth_token' => 'encrypted',
            'last_used_at' => 'datetime',
            'paused_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Signed in, and still accepted by its push service.
     *
     * @param  Builder<PushDevice>  $query
     */
    public function scopeReachable(Builder $query): void
    {
        $query->whereNull('paused_at')->whereNull('expired_at');
    }

    public function isReachable(): bool
    {
        return $this->paused_at === null && $this->expired_at === null;
    }
}
