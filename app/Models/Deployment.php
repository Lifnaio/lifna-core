<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Deployment extends Model
{
    use HasFactory;

    protected $fillable = [
        'site_id', 'environment_id', 'triggered_by', 'branch', 'commit_hash',
        'commit_message', 'status', 'trigger', 'log', 'started_at', 'finished_at',
        'duration_seconds', 'pre_deploy_backup_id', 'steps',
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

    public function environment()
    {
        return $this->belongsTo(Environment::class);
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
