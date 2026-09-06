<?php

namespace App\Models;

use App\Enums\PilotTaskState;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PilotTask extends Model
{
    public const int MAX_REPAIR_ATTEMPTS = 3;

    protected $attributes = [
        'state' => 'detected',
    ];

    protected $fillable = [
        'site_id', 'type', 'security_finding_id', 'state', 'provider', 'repository', 'branch', 'commit_sha',
        'environment_id', 'pull_request_number', 'pull_request_url', 'ci_status', 'repair_attempts',
        'notified_at', 'expires_at', 'security_audit_id',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'state' => PilotTaskState::class,
            'repair_attempts' => 'integer',
            'notified_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @param array<string, mixed> $metadata */
    public function transitionTo(PilotTaskState $next, string $message, array $metadata = []): void
    {
        $current = $this->state;

        if (! $current->canTransitionTo($next)) {
            throw new LogicException("Invalid Pilot task transition from {$current->value} to {$next->value}.");
        }

        if ($current !== $next) {
            $this->update(['state' => $next]);
        }

        $this->events()->create([
            'site_id' => $this->site_id,
            'type' => 'task_state_changed',
            'status' => $next->value,
            'message' => $message,
            'metadata' => $metadata,
        ]);
    }

    /** @return Attribute<PilotTaskState, PilotTaskState|string> */
    protected function state(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): PilotTaskState => $value instanceof PilotTaskState
                ? $value
                : PilotTaskState::tryFrom(is_string($value) && $value !== '' ? $value : PilotTaskState::Detected->value) ?? PilotTaskState::Detected,
            set: fn (PilotTaskState|string $value): string => $value instanceof PilotTaskState ? $value->value : $value,
        );
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<SecurityFinding, $this> */
    public function finding(): BelongsTo
    {
        return $this->belongsTo(SecurityFinding::class, 'security_finding_id');
    }

    /** @return BelongsToMany<SecurityFinding, $this> */
    public function findings(): BelongsToMany
    {
        return $this->belongsToMany(SecurityFinding::class, 'pilot_task_findings');
    }

    /** @return Collection<int, SecurityFinding> */
    public function advisoryFindings(): Collection
    {
        return $this->findings->isNotEmpty()
            ? $this->findings
            : new Collection($this->finding ? [$this->finding] : []);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return HasMany<PilotEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PilotEvent::class);
    }

    /** @return HasMany<PilotValidationResult, $this> */
    public function validations(): HasMany
    {
        return $this->hasMany(PilotValidationResult::class);
    }

    public function githubCompareUrl(): ?string
    {
        $site = $this->site;
        if (! $site instanceof Site || $site->git_provider !== 'github' || blank($site->git_remote_url) || blank($this->branch)) {
            return null;
        }

        if (! preg_match('/github\.com[:\/]([^\/:]+\/[^\/]+?)(?:\.git)?$/', (string) $site->git_remote_url, $matches)) {
            return null;
        }

        $repository = preg_replace('/\.git$/', '', $matches[1]);
        $base = filled($site->git_default_branch) ? (string) $site->git_default_branch : 'main';
        $branch = (string) $this->branch;
        if (! is_string($repository)) {
            return null;
        }

        return 'https://github.com/' . $repository . '/compare/' . rawurlencode($base . '...' . $branch);
    }
}
