<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One hour of request timings for an environment. The histogram counts requests per
 * PerformanceService::BUCKETS_MS bucket, so hours can be merged and percentiles read back.
 *
 * @property int $id
 * @property int $environment_id
 * @property \Illuminate\Support\Carbon $hour
 * @property int $requests
 * @property int $total_ms
 * @property int $max_ms
 * @property int $server_errors
 * @property int $client_errors
 * @property int $max_memory_kb
 * @property list<int> $histogram
 */
class PerformanceHour extends Model
{
    use MassPrunable;

    protected $fillable = ['environment_id', 'hour', 'requests', 'total_ms', 'max_ms', 'server_errors', 'client_errors', 'max_memory_kb', 'histogram'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'hour' => 'datetime',
            'requests' => 'integer',
            'total_ms' => 'integer',
            'max_ms' => 'integer',
            'server_errors' => 'integer',
            'max_memory_kb' => 'integer',
            'histogram' => 'array',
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
