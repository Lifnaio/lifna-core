<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A preview that Lifna built for a pull request Pilot opened. The environment
 * itself is an ordinary preview; this row ties it to the Pilot connection, so
 * Pilot can find and restart only the previews of its own pull requests.
 *
 * @property int $id
 * @property string $public_id
 * @property int $site_id
 * @property int|null $environment_id
 * @property int|null $user_id
 * @property int|null $mcp_grant_id
 * @property string $branch
 * @property string|null $commit_sha
 * @property int|null $pull_request_number
 * @property bool $created_environment
 * @property \Illuminate\Support\Carbon|null $removed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Site|null $site
 * @property-read Environment|null $environment
 */
class PreviewRequest extends Model
{
    protected $fillable = [
        'site_id', 'environment_id', 'user_id', 'mcp_grant_id', 'branch', 'commit_sha',
        'pull_request_number', 'created_environment', 'removed_at',
    ];

    #[\Override]
    protected static function booted(): void
    {
        static::creating(function (PreviewRequest $request): void {
            $request->public_id = $request->public_id ?: 'prv_' . Str::lower((string) Str::ulid());
        });
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'pull_request_number' => 'integer',
            'created_environment' => 'boolean',
            'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class)->withTrashed();
    }

    /**
     * @param  Builder<PreviewRequest>  $query
     * @return Builder<PreviewRequest>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }
}
