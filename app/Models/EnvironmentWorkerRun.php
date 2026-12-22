<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of a scheduled job, kept so its history and output can be read after later runs.
 *
 * @property int $id
 * @property int $environment_worker_id
 * @property string $trigger
 * @property int|null $user_id
 * @property string $status
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property int|null $duration_seconds
 * @property string|null $output
 */
class EnvironmentWorkerRun extends Model
{
    public const int KEEP_PER_WORKER = 50;

    protected $fillable = [
        'environment_worker_id', 'trigger', 'user_id', 'status', 'started_at', 'finished_at', 'duration_seconds', 'output',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }

    /** @return BelongsTo<EnvironmentWorker, $this> */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(EnvironmentWorker::class, 'environment_worker_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function durationLabel(): string
    {
        $seconds = $this->duration_seconds;
        if ($seconds === null) {
            return $this->status === 'running' ? 'Running' : '—';
        }

        return $seconds < 60 ? "{$seconds} s" : intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s';
    }
}
