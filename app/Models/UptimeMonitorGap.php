<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A stretch of time when Lifna could not check sites at all: its own network was down, or the
 * checks were not running. Availability treats it as unknown rather than up or down.
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property string $reason
 */
class UptimeMonitorGap extends Model
{
    use MassPrunable;

    public const string MONITOR_OFFLINE = 'monitor_offline';

    public const string NOT_RUNNING = 'not_running';

    protected $fillable = ['started_at', 'ended_at', 'reason'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::whereNotNull('ended_at')->where('ended_at', '<', now()->subDays(UptimeIncident::RETENTION_DAYS));
    }
}
