<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One hour of one container's CPU and memory, added up from the Pod's five-minute readings. CPU is a
 * share of the whole server at the time, so it stays right after a resize.
 *
 * @property int $id
 * @property int $server_id
 * @property int $site_id
 * @property int|null $environment_id null for the services every environment shares
 * @property string $service
 * @property string $container
 * @property \Illuminate\Support\Carbon $hour
 * @property int $samples
 * @property float $cpu_total
 * @property float $cpu_max
 * @property float $cpu_last
 * @property int $memory_total
 * @property int $memory_max
 * @property int $memory_last
 * @property int $memory_limit 0 when the container has no cap
 * @property \Illuminate\Support\Carbon $recorded_at
 */
class ServiceUsageHour extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $fillable = [
        'server_id', 'site_id', 'environment_id', 'service', 'container', 'hour', 'samples', 'cpu_total', 'cpu_max', 'cpu_last',
        'memory_total', 'memory_max', 'memory_last', 'memory_limit', 'recorded_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'environment_id' => 'integer',
            'hour' => 'datetime',
            'samples' => 'integer',
            'cpu_total' => 'float',
            'cpu_max' => 'float',
            'cpu_last' => 'float',
            'memory_total' => 'integer',
            'memory_max' => 'integer',
            'memory_last' => 'integer',
            'memory_limit' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('hour', '<', now()->subDays(max(1, config()->integer('lifna.autoscale.usage_retention_days', 30))));
    }
}
