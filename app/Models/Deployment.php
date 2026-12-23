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
     * The deploy that ran in place of this one. Only a waiting push is ever cancelled, and always because a newer
     * deploy of the same branch covered it; which one is written in its log.
     */
    public function replacedById(): ?int
    {
        if ($this->status !== 'cancelled' || preg_match('/(?:Superseded by|Included in) deployment #(\d+)/', (string) $this->log, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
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
        if (! $this->duration_seconds) {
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
