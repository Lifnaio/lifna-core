<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Action extends Model
{
    protected $fillable = [
        'site_id', 'environment_id', 'user_id',
        'type', 'status', 'progress', 'message', 'log', 'metadata',
        'started_at', 'finished_at', 'duration_seconds',
    ];

    protected $casts = [
        'metadata' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'duration_seconds' => 'integer',
        'progress' => 'integer',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['pending', 'running'], true);
    }

    public function appendLog(string $line): void
    {
        $this->log = ($this->log ?? '') . '[' . now()->toTimeString() . '] ' . $line . "\n";
        $this->save();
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

    public function succeed(string $message = 'Done.'): void
    {
        $finished = now();
        $this->update([
            'status' => 'success',
            'progress' => 100,
            'message' => $message,
            'finished_at' => $finished,
            'duration_seconds' => $this->started_at ? (int) abs($this->started_at->diffInSeconds($finished)) : null,
        ]);
        $this->appendLog($message);
    }

    public function fail(string $message): void
    {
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
            'promote' => 'Branch merge',
            'cron' => 'Cron',
            'cdn' => 'CDN',
            'ssl' => 'SSL',
            'code_push' => 'Code push',
            default => ucfirst(str_replace('_', ' ', $this->type)),
        };
    }

    /** Tone token used by x-activity-item to pick colours/icons. */
    public function getToneAttribute(): string
    {
        if ($this->type === 'code_push') {
            return match ($this->metadata['deployment_status'] ?? null) {
                'queued', 'deploying', 'failed', 'superseded' => 'warning',
                default => 'success',
            };
        }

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
        if ($this->type === 'code_push') {
            return 'lucide:github';
        }

        return match ($this->status) {
            'success' => 'lucide:check-circle-2',
            'failed' => 'lucide:x-circle',
            'cancelled' => 'lucide:circle-slash',
            'pending', 'running' => 'lucide:loader-2',
            default => 'lucide:circle',
        };
    }

    public function getActivityIconAttribute(): string
    {
        if (in_array($this->status, ['failed', 'cancelled', 'pending', 'running'], true)) {
            return $this->getStatusIconAttribute();
        }

        return match ($this->type) {
            'deploy' => 'lucide:rocket',
            'sync' => 'lucide:refresh-cw',
            'cache_clear' => 'lucide:eraser',
            'backup' => 'lucide:archive',
            'restore' => 'lucide:history',
            'env_var_change' => 'lucide:key-round',
            'provision' => 'lucide:server-cog',
            'sanitize' => 'lucide:database',
            'shell' => 'lucide:terminal',
            'drupal_admin_login' => 'lucide:log-in',
            'db_query' => 'lucide:database-zap',
            'restart' => 'lucide:rotate-cw',
            'promote' => 'lucide:git-merge',
            'cron' => 'lucide:clock-3',
            'cdn' => 'lucide:cloud',
            'ssl' => 'lucide:shield-check',
            'code_push' => 'lucide:github',
            default => $this->getStatusIconAttribute(),
        };
    }

    public function getIconToneAttribute(): string
    {
        if (in_array($this->status, ['failed', 'cancelled', 'pending', 'running'], true)) {
            return $this->getToneAttribute();
        }

        return match ($this->type) {
            'deploy', 'provision', 'restart' => 'purple',
            'sync', 'promote', 'code_push' => 'blue',
            'cache_clear', 'cron' => 'amber',
            'backup', 'restore' => 'slate',
            'env_var_change', 'shell', 'drupal_admin_login' => 'violet',
            'db_query', 'sanitize' => 'cyan',
            'cdn' => 'orange',
            'ssl' => 'emerald',
            default => $this->getToneAttribute(),
        };
    }

    /**
     * Human-friendly title — stronger than the raw `message`. We try to make a
     * verb phrase out of the type ("Cache rebuild", "Deploy") and append the
     * outcome ("failed", "completed"). Falls back to message if nothing better.
     */
    public function getActivityTitleAttribute(): string
    {
        if ($this->type === 'code_push') {
            return 'Code pushed';
        }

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
            'promote' => 'Branch merge',
            'cron' => 'Cron run',
            'cdn' => 'CDN update',
            'ssl' => 'SSL certificate',
            'code_push' => 'Code push',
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
