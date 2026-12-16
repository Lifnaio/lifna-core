<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Pod's CPU, memory and disk use at one moment, kept from heartbeats so resize decisions can
 * look at a day of use rather than the latest reading.
 *
 * @property int $id
 * @property int $server_id
 * @property \Illuminate\Support\Carbon $recorded_at
 * @property int $cpu_cores
 * @property float $load_1m
 * @property int $cpu_percent
 * @property int $memory_percent
 * @property int $disk_percent
 */
class ServerUsageSample extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $fillable = ['server_id', 'recorded_at', 'cpu_cores', 'load_1m', 'cpu_percent', 'memory_percent', 'disk_percent'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'cpu_cores' => 'integer',
            'load_1m' => 'float',
            'cpu_percent' => 'integer',
            'memory_percent' => 'integer',
            'disk_percent' => 'integer',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('recorded_at', '<', now()->subDays(max(1, config()->integer('lifna.autoscale.usage_retention_days', 30))));
    }
}
