<?php

namespace App\Models;

use App\Services\LogRedactor;
use Illuminate\Database\Eloquent\Model;

class Action extends Model
{
    protected $fillable = [
        'site_id', 'environment_id', 'user_id',
        'type', 'status', 'progress', 'message', 'log', 'metadata', 'steps',
        'started_at', 'finished_at', 'duration_seconds',
    ];

    protected $casts = [
        'metadata' => 'array',
        'steps' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'duration_seconds' => 'integer',
        'progress' => 'integer',
    ];

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function environment()
    {
        return $this->belongsTo(Environment::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['pending', 'running'], true);
    }

    public function getOperationStateAttribute(): string
    {
        if ($this->status === 'pending') {
            return 'Queued';
        }
        if ($this->status === 'success') {
            return 'Completed';
        }
        if ($this->status === 'failed') {
            return 'Failed';
        }
        if ($this->status === 'cancelled') {
            return 'Cancelled';
        }

        $currentStep = collect($this->steps ?? [])->firstWhere('status', 'running');

        return match ($currentStep['key'] ?? null) {
            'backup', 'prepare_release', 'prepare', 'allocate', 'runtime', 'environment' => 'Preparing',
            'health', 'verify' => 'Verifying',
            default => 'Deploying',
        };
    }

    public function appendLog(string $line): void
    {
        $this->log = ($this->log ?? '') . '[' . now()->toTimeString() . '] ' . $line . "\n";
        $this->save();
    }

    public function setLogAttribute(?string $value): void
    {
        $this->attributes['log'] = $value === null ? null : app(LogRedactor::class)->redact($value);
    }

    public function progress(int $pct, ?string $message = null): void
    {
        $update = ['status' => 'running', 'progress' => max(0, min(100, $pct))];
        if ($message !== null) {
            $update['message'] = $message;
        }
        $this->update($update);
        if ($message !== null) {
            $this->appendLog($message);
        }
    }

    /** @param array<int, array{key: string, label: string, status?: string}> $steps */
    public function setSteps(array $steps): void
    {
        $this->update([
            'steps' => array_map(fn (array $step) => [
                ...$step,
                'status' => $step['status'] ?? 'pending',
            ], $steps),
        ]);
    }

    public function startStep(string $key, int $progress, string $message): void
    {
        foreach ($this->steps ?? [] as $step) {
            if (($step['status'] ?? null) === 'running' && ($step['key'] ?? null) !== $key) {
                $this->updateStep((string) $step['key'], 'success');
            }
        }
        $this->updateStep($key, 'running');
        $this->progress($progress, $message);
    }

    public function completeStep(string $key): void
    {
        $this->updateStep($key, 'success');
    }

    public function skipStep(string $key): void
    {
        $this->updateStep($key, 'skipped');
    }

    public function warnStep(string $key): void
    {
        $this->updateStep($key, 'warning');
    }

    private function updateStep(string $key, string $status): void
    {
        $steps = $this->steps ?? [];
        foreach ($steps as $index => $step) {
            if (($step['key'] ?? null) !== $key) {
                continue;
            }

            $steps[$index]['status'] = $status;
            $steps[$index][$status === 'running' ? 'started_at' : 'finished_at'] = now()->toIso8601String();
            $this->update(['steps' => $steps]);

            return;
        }
    }

    public function succeed(string $message = 'Done.'): void
    {
        $finished = now();
        $steps = array_map(function (array $step) use ($finished): array {
            $status = $step['status'] ?? 'pending';
            if ($status === 'running') {
                $step['status'] = 'success';
                $step['finished_at'] = $finished->toIso8601String();
            } elseif ($status === 'pending') {
                $step['status'] = 'skipped';
            }

            return $step;
        }, $this->steps ?? []);
        $this->update([
            'status' => 'success',
            'progress' => 100,
            'message' => $message,
            'steps' => $steps,
            'finished_at' => $finished,
            'duration_seconds' => $this->started_at ? (int) abs($this->started_at->diffInSeconds($finished)) : null,
        ]);
        $this->appendLog($message);
    }

    public function fail(string $message): void
    {
        foreach ($this->steps ?? [] as $step) {
            if (($step['status'] ?? null) === 'running') {
                $this->updateStep((string) $step['key'], 'failed');
                break;
            }
        }
        $finished = now();
        $this->update([
            'status' => 'failed',
            'message' => substr($message, 0, 480),
            'finished_at' => $finished,
            'duration_seconds' => $this->started_at ? (int) abs($this->started_at->diffInSeconds($finished)) : null,
        ]);
        $this->appendLog('FAILED: ' . $message);
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            'deploy' => 'Deploy',
            'sync' => 'Sync',
            'cache_clear' => 'Clear cache',
            'backup' => 'Backup',
            'restore' => 'Restore',
            'env_var_change' => 'Env var change',
            'provision' => 'Provision',
            'sanitize' => 'Sanitize DB',
            'shell' => 'Shell session',
            'drupal_admin_login' => 'Drupal admin login',
            'db_query' => 'DB query',
            'restart' => 'Restart container',
            'promote_db' => 'Promote DB to MariaDB',
            'promote' => 'Branch merge',
            'cron' => 'Cron',
            'cdn' => 'CDN',
            default => ucfirst(str_replace('_', ' ', $this->type)),
        };
    }

    /** Tone token used by x-activity-item to pick colours/icons. */
    public function getToneAttribute(): string
    {
        return match ($this->status) {
            'success' => 'success',
            'failed' => 'failed',
            'cancelled' => 'warning',
            'pending', 'running' => 'running',
            default => 'neutral',
        };
    }

    public function getStatusIconAttribute(): string
    {
        return match ($this->status) {
            'success' => 'lucide:check-circle-2',
            'failed' => 'lucide:x-circle',
            'cancelled' => 'lucide:circle-slash',
            'pending', 'running' => 'lucide:loader-2',
            default => 'lucide:circle',
        };
    }

    /**
     * Human-friendly title — stronger than the raw `message`. We try to make a
     * verb phrase out of the type ("Cache rebuild", "Deploy") and append the
     * outcome ("failed", "completed"). Falls back to message if nothing better.
     */
    public function getActivityTitleAttribute(): string
    {
        $verbs = [
            'deploy' => 'Deploy',
            'sync' => 'Sync',
            'cache_clear' => 'Cache rebuild',
            'backup' => 'Backup',
            'restore' => 'Restore',
            'env_var_change' => 'Env var change',
            'provision' => 'Provision',
            'sanitize' => 'Sanitize',
            'shell' => 'Shell session',
            'drupal_admin_login' => 'Drupal admin login',
            'db_query' => 'DB query',
            'restart' => 'Container restart',
            'promote_db' => 'DB promotion',
            'promote' => 'Branch merge',
            'cron' => 'Cron run',
            'cdn' => 'CDN update',
        ];
        $verb = $verbs[$this->type] ?? ucfirst(str_replace('_', ' ', $this->type));
        $outcome = match ($this->status) {
            'success' => 'completed',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            'running' => 'running',
            'pending' => 'queued',
            default => $this->status,
        };

        return $verb . ' ' . $outcome;
    }
}
