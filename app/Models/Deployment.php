<?php

namespace App\Models;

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

    public function triggeredBy()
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

    /** Headline for the commit, skipping GitHub's "Merge pull request #N from …" line. */
    public function commitSummary(): string
    {
        $lines = array_values(array_filter(
            array_map(trim(...), preg_split('/\R/', (string) $this->commit_message) ?: []),
            fn (string $line): bool => $line !== '',
        ));

        if ($lines === []) {
            return $this->branch ?? '';
        }

        if (preg_match('/^Merge pull request #\d+/', $lines[0]) && isset($lines[1])) {
            return $lines[1];
        }

        return $lines[0];
    }

    public function pullRequestNumber(): ?int
    {
        $firstLine = trim(strtok((string) $this->commit_message, "\n") ?: '');

        if (preg_match('/^Merge pull request #(\d+)/', $firstLine, $m) || preg_match('/\(#(\d+)\)$/', $firstLine, $m)) {
            return (int) $m[1];
        }

        return null;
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
