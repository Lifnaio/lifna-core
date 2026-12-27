<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's permission for Lifna administrators to open one site until a set time.
 *
 * @property int $id
 * @property int $site_id
 * @property int|null $granted_by_id
 * @property string|null $note
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property int|null $ended_by_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read Site|null $site
 * @property-read User|null $grantedBy
 * @property-read User|null $endedBy
 */
class SupportAccessGrant extends Model
{
    protected $fillable = ['site_id', 'granted_by_id', 'note', 'expires_at', 'ended_at', 'ended_by_id'];

    #[\Override]
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /**
     * @param  Builder<SupportAccessGrant>  $query
     * @return Builder<SupportAccessGrant>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where('expires_at', '>', now());
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<User, $this> */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_id');
    }

    /** @return HasMany<SupportAccessEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SupportAccessEvent::class);
    }
}
