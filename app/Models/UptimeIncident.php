<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A stretch of time a live site didn't answer Lifna's uptime checks. Open while resolved_at is null.
 *
 * @property int $id
 * @property int $environment_id
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon|null $resolved_at
 * @property string $reason
 * @property string $cause
 */
class UptimeIncident extends Model
{
    use MassPrunable;

    public const int RETENTION_DAYS = 90;

    public const string CAUSE_SITE = 'site';

    public const string CAUSE_SERVER = 'server';

    protected $fillable = ['environment_id', 'started_at', 'resolved_at', 'reason', 'cause'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::whereNotNull('resolved_at')->where('resolved_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
