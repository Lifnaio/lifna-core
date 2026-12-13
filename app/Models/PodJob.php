<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One signed operation for one Pod. Params are encrypted because later operations carry
 * per-operation secrets.
 *
 * @property int $id
 * @property string $job_id
 * @property int $server_id
 * @property int|null $environment_id
 * @property string $operation
 * @property int $operation_version
 * @property array<string, mixed> $params
 * @property string $idempotency_key
 * @property bool $idempotent
 * @property string $status
 * @property int $attempt
 * @property int $max_attempts
 * @property int $timeout_seconds
 * @property int $progress
 * @property string|null $step
 * @property int $last_sequence
 * @property string|null $log
 * @property array<string, mixed>|null $result
 * @property string|null $error
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $lease_expires_at
 * @property \Illuminate\Support\Carbon|null $cancel_requested_at
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 */
class PodJob extends Model
{
    public const ACTIVE = ['leased', 'running'];

    public const FINAL = ['succeeded', 'failed', 'cancelled', 'timed_out', 'lost'];

    protected $fillable = [
        'job_id', 'server_id', 'environment_id', 'operation', 'operation_version', 'params',
        'idempotency_key', 'idempotent', 'status', 'attempt', 'max_attempts', 'timeout_seconds',
        'progress', 'step', 'last_sequence', 'log', 'result', 'error',
        'expires_at', 'lease_expires_at', 'cancel_requested_at', 'started_at', 'finished_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'params' => 'encrypted:array',
            'idempotent' => 'boolean',
            'result' => 'array',
            'expires_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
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
}
