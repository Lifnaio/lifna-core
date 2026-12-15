<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One hour of timings for one normalised path, for the slowest pages list.
 *
 * @property int $id
 * @property int $environment_id
 * @property \Illuminate\Support\Carbon $hour
 * @property string $method
 * @property string $path
 * @property int $requests
 * @property int $total_ms
 * @property int $max_ms
 * @property int $server_errors
 */
class PerformanceRoute extends Model
{
    use MassPrunable;

    protected $fillable = ['environment_id', 'hour', 'method', 'path', 'requests', 'total_ms', 'max_ms', 'server_errors'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'hour' => 'datetime',
            'requests' => 'integer',
            'total_ms' => 'integer',
            'max_ms' => 'integer',
            'server_errors' => 'integer',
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
        return static::where('hour', '<', now()->subDays(max(1, config()->integer('lifna.performance.retention_days', 30))));
    }
}
