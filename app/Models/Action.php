<?php

namespace App\Models;

use App\Services\LogRedactor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Action extends Model
{
    public const array CONSOLE_TYPES = ['shell', 'console_command', 'db_query'];

    protected $fillable = [
        'site_id', 'environment_id', 'user_id',
        'type', 'status', 'progress', 'message', 'log', 'metadata', 'steps',
        'started_at', 'finished_at', 'duration_seconds', 'heartbeat_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'steps' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'duration_seconds' => 'integer',
        'progress' => 'integer',
        'heartbeat_at' => 'datetime',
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

    /** "Step 3 of 7: Running drush updb" while a step runs, using its latest message, otherwise the message alone. */
    public function currentStepKey(): ?string
    {
        $running = collect($this->steps ?? [])->firstWhere('status', 'running');

        return is_array($running) && is_string($running['key'] ?? null) ? $running['key'] : null;
    }

    public function currentStepLine(): ?string
    {
        $steps = $this->steps ?? [];
        foreach ($steps as $index => $step) {
            if (($step['status'] ?? null) === 'running') {
                return 'Step ' . ($index + 1) . ' of ' . count($steps) . ': ' . (rtrim((string) $this->message, '. ') ?: $step['label']);
            }
        }

        return $this->status === 'pending' ? 'Waiting to start' : $this->message;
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
            'steps' => array_map(fn (array $step): array => [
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
            // An audit entry is over as soon as it starts, so what it says must stay what happened.
            'message' => $this->type === 'audit' && $message === 'Done.' ? $this->message : $message,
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
            'data_push' => 'Data upload',
            'data_pull' => 'Data download',
            'cache_clear' => 'Clear cache',
            'backup' => 'Backup',
            'restore' => 'Restore',
            'env_var_change' => 'Env var change',
            'commands_change' => 'Build and deploy commands',
            'workers_change' => 'Workers',
            'provision' => 'Provision',
            'sanitize' => 'Sanitize DB',
            'shell' => 'Console session',
            'console_command' => 'Console command',
            'drupal_admin_login' => 'Drupal admin login',
            'db_query' => 'DB query',
            'restart' => 'Restart container',
            'promote' => 'Branch merge',
            'cron' => 'Cron',
            'installer_reset' => 'Installer reset',
            'cdn' => 'CDN',
            'ssl' => 'SSL',
            'code_push' => 'Code push',
            'drush' => 'Drush',
            'environment_delete' => 'Delete environment',
            'move' => 'Move to another server',
            'connect_repository' => 'Connect repository',
            'ownership_change' => 'Change of owner',
            'staging_server' => 'Staging server',
            'resource_preset' => 'Memory and CPU',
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
            'data_push' => 'lucide:upload',
            'data_pull' => 'lucide:download',
            'cache_clear' => 'lucide:eraser',
            'backup' => 'lucide:archive',
            'restore' => 'lucide:history',
            'env_var_change' => 'lucide:key-round',
            'commands_change' => 'lucide:square-code',
            'workers_change' => 'lucide:cog',
            'provision' => 'lucide:server-cog',
            'sanitize' => 'lucide:database',
            'shell', 'console_command' => 'lucide:terminal',
            'drupal_admin_login' => 'lucide:log-in',
            'db_query' => 'lucide:database-zap',
            'restart' => 'lucide:rotate-cw',
            'promote' => 'lucide:git-merge',
            'cron' => 'lucide:clock-3',
            'installer_reset' => 'lucide:rotate-ccw',
            'cdn' => 'lucide:cloud',
            'ssl' => 'lucide:shield-check',
            'code_push' => 'lucide:github',
            'drush' => 'lucide:square-terminal',
            'environment_delete' => 'lucide:trash-2',
            'move' => 'lucide:arrow-right-left',
            'ownership_change' => 'lucide:user-round-check',
            'staging_server' => 'lucide:server',
            default => $this->getStatusIconAttribute(),
        };
    }

    public function getIconToneAttribute(): string
    {
        if (in_array($this->status, ['failed', 'cancelled', 'pending', 'running'], true)) {
            return $this->getToneAttribute();
        }

        return match ($this->type) {
            'deploy', 'provision', 'restart', 'move', 'ownership_change' => 'purple',
            'sync', 'data_push', 'data_pull', 'promote', 'code_push' => 'blue',
            'cache_clear', 'cron' => 'amber',
            'backup', 'restore' => 'slate',
            'env_var_change', 'commands_change', 'workers_change', 'shell', 'console_command', 'drupal_admin_login' => 'violet',
            'db_query', 'sanitize', 'installer_reset' => 'cyan',
            'cdn' => 'orange',
            'ssl' => 'emerald',
            default => $this->getToneAttribute(),
        };
    }

    public function getCommitSubjectAttribute(): ?string
    {
        $raw = match ($this->type) {
            'code_push' => $this->message,
            'deploy' => $this->metadata['commit_message'] ?? null,
            default => null,
        };
        if (! is_string($raw) || trim($raw) === '' || $raw === 'Push received from GitHub.') {
            return null;
        }

        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/', $raw) ?: []), fn (string $line): bool => $line !== ''));
        $subject = $lines[0];

        // GitHub merge commits lead with "Merge pull request #N from owner/branch"; the PR title on the next line is what people recognise.
        if (preg_match('/^Merge pull request (#\d+) from \S+$/', $subject, $m) && isset($lines[1])) {
            return $m[1] . ' ' . $lines[1];
        }

        return $subject;
    }

    public function getDurationLabelAttribute(): ?string
    {
        if ($this->duration_seconds === null || $this->type === 'code_push') {
            return null;
        }

        return $this->duration_seconds < 60
            ? $this->duration_seconds . 's'
            : intdiv($this->duration_seconds, 60) . 'm ' . ($this->duration_seconds % 60) . 's';
    }

    /** Extra line under the title; null when the message only repeats what the title and meta row already say. */
    public function getActivityDetailAttribute(): ?string
    {
        $message = is_string($this->message) ? trim($this->message) : '';
        if ($message === '' || strcasecmp(rtrim($message, '.'), $this->activity_title) === 0 || $this->type === 'code_push') {
            return null;
        }
        if ($this->status === 'success' && in_array($this->type, ['deploy', 'cron'], true)) {
            return null;
        }

        return $message;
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
            'sync' => 'Copy',
            'cache_clear' => 'Cache rebuild',
            'backup' => 'Backup',
            'restore' => 'Restore',
            'env_var_change' => 'Env var change',
            'commands_change' => 'Build and deploy commands update',
            'workers_change' => 'Workers update',
            'provision' => 'Setup',
            'sanitize' => 'Personal data removal',
            'shell' => 'Console session',
            'console_command' => 'Console command',
            'drupal_admin_login' => 'Drupal admin login',
            'db_query' => 'DB query',
            'restart' => 'Container restart',
            'promote' => 'Branch merge',
            'cron' => 'Cron run',
            'installer_reset' => 'Installer reset',
            'cdn' => 'CDN update',
            'ssl' => 'SSL certificate',
            'code_push' => 'Code push',
            'environment_delete' => 'Environment deletion',
            'ownership_change' => 'Change of owner',
            'staging_server' => 'Staging server',
            'data_push' => 'DDEV upload',
            'data_pull' => 'DDEV download',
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
