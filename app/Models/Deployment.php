<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Deployment extends Model
{
    use HasFactory;

    protected $fillable = [
        'site_id', 'environment_id', 'triggered_by', 'branch', 'commit_hash',
        'commit_message', 'status', 'trigger', 'log', 'started_at', 'finished_at',
        'duration_seconds', 'pre_deploy_backup_id', 'steps', 'release_id',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'steps' => 'array',
        ];
    }

    /**
     * Queued pushes a person still needs to release. Branch-deletion pushes carry an
     * all-zero hash and were queued before the webhook ignored them.
     *
     * @param  Builder<Deployment>  $query
     */
    public function scopeAwaitingRelease(Builder $query): void
    {
        $query->where('status', 'queued')
            ->where(fn (Builder $q) => $q->whereNull('commit_hash')->orWhere('commit_hash', 'not like', '0000000%'));
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return BelongsTo<Release, $this> */
    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class);
    }

    /** @return BelongsTo<User, $this> */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }

    public function isSuccess(): bool
    {
        return $this->status === 'success';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isInProgress(): bool
    {
        return in_array($this->status, ['pending', 'running'], true);
    }

    /**
     * The deploy that ran in place of this waiting push. The status alone cannot tell this from a deploy someone
     * stopped; the log names the deploy that covered it.
     */
    public function replacedById(): ?int
    {
        if ($this->status !== 'cancelled' || preg_match('/(?:Superseded by|Included in) deployment #(\d+)/', (string) $this->log, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    /** Whether it failed and put the code back to the version before it. The log is the only record of that. */
    public function wasRolledBack(): bool
    {
        return $this->status === 'failed'
            && str_contains((string) $this->log, 'Rolling code back to commit')
            && ! str_contains((string) $this->log, 'Code rollback failed');
    }

    /**
     * The one word every page uses for where this deployment is. Pass the action running it to tell building from deploying.
     *
     * @return array{tone: 'success'|'danger'|'warning'|'info'|'neutral', label: string}
     */
    public function state(?Action $action = null): array
    {
        return match ($this->status) {
            'success' => ['tone' => 'success', 'label' => 'Succeeded'],
            'failed' => ['tone' => 'danger', 'label' => $this->wasRolledBack() ? 'Failed, rolled back' : 'Failed'],
            'pending' => ['tone' => 'info', 'label' => 'Queued'],
            'running' => ['tone' => 'info', 'label' => in_array($action?->currentStepKey(), ['prepare_release', 'build'], true) ? 'Building' : 'Deploying'],
            'queued' => ['tone' => 'warning', 'label' => 'Waiting for release'],
            'cancelled' => ['tone' => 'neutral', 'label' => $this->replacedById() === null ? 'Cancelled' : 'Replaced'],
            default => ['tone' => 'neutral', 'label' => ucfirst((string) $this->status)],
        };
    }

    /** Who or what began it, in words that are true now: a change still waiting has been pushed or queued, not released. */
    public function startedBy(): string
    {
        $who = $this->triggeredBy instanceof User ? $this->triggeredBy->name : null;

        return match (true) {
            $this->trigger === 'auto' => $who === null ? "Push to {$this->branch}" : "Pushed by {$who}",
            $who === null => 'Lifna',
            $this->status === 'queued', $this->replacedById() !== null => "Queued by {$who}",
            $this->environment?->isProduction() === true => "Released by {$who}",
            default => "Started by {$who}",
        };
    }

    /** A duration, or why there isn't one. Nothing recorded is not the same as no time at all. */
    public function durationLabel(): string
    {
        return $this->duration_formatted ?? match (true) {
            $this->isInProgress() => 'Still running',
            $this->status === 'queued' => 'Not started',
            $this->replacedById() !== null => 'Did not run',
            default => 'Not recorded',
        };
    }

    public function shortCommit(): string
    {
        return substr((string) $this->commit_hash, 0, 7) ?: '#' . $this->id;
    }

    /** The action that carries this deploy's live steps. A deploy started before actions recorded their deployment has none once it ends. */
    public function deployAction(): ?Action
    {
        $actions = fn () => Action::query()->where('environment_id', $this->environment_id)->where('type', 'deploy')->latest('id');

        return $actions()->where('metadata->deployment_id', $this->id)->first()
            ?? ($this->isInProgress() ? $actions()->whereIn('status', ['pending', 'running'])->whereNull('metadata->deployment_id')->first() : null);
    }

    public function getDurationFormattedAttribute(): ?string
    {
        if ($this->duration_seconds === null) {
            return null;
        }
        $mins = intdiv($this->duration_seconds, 60);
        $secs = $this->duration_seconds % 60;

        return $mins > 0 ? "{$mins}m {$secs}s" : "{$secs}s";
    }

    // Append a log line — never log secrets or personal data
    public function appendLog(string $line): void
    {
        $this->log = ($this->log ?? '') . '[' . now()->toTimeString() . '] ' . $line . "\n";
        $this->save();
    }
}
