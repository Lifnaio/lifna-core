<?php

namespace App\Models;

use App\Enums\PilotTaskState;
use Illuminate\Database\Eloquent\Builder;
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

    /** @var array<string, int> */
    /** @var array<string, array{label: string, states: list<PilotTaskState>}> */
    private const array PROGRESS_STAGES = [
        'queued' => ['label' => 'Queued', 'short' => 'Queued', 'states' => [PilotTaskState::Detected]],
        'branch' => ['label' => 'Creating branch', 'short' => 'Branch', 'states' => [PilotTaskState::Planning, PilotTaskState::BranchCreated]],
        'preview' => ['label' => 'Updating packages and copying production data', 'short' => 'Update', 'states' => [PilotTaskState::UpdateApplied, PilotTaskState::EnvironmentBuilding]],
        'validation' => ['label' => 'Validating the update', 'short' => 'Validate', 'states' => [PilotTaskState::Testing]],
        'ci' => ['label' => 'Waiting for repository CI', 'short' => 'CI', 'states' => [PilotTaskState::CiPending]],
        'done' => ['label' => 'Ready for review', 'short' => 'Review', 'states' => [PilotTaskState::ReadyForReview, PilotTaskState::Resolved]],
    ];

    protected $attributes = [
        'state' => 'detected',
    ];

    protected $fillable = [
        'site_id', 'type', 'security_finding_id', 'state', 'provider', 'repository', 'branch', 'commit_sha',
        'environment_id', 'pull_request_number', 'pull_request_url', 'ci_status', 'repair_attempts',
        'notified_at', 'expires_at', 'security_audit_id', 'heartbeat_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'repair_attempts' => 'integer',
            'notified_at' => 'datetime',
            'expires_at' => 'datetime',
            'heartbeat_at' => 'datetime',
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

    public function isInProgress(): bool
    {
        return ! in_array($this->state, [PilotTaskState::ReadyForReview, PilotTaskState::Resolved, PilotTaskState::NeedsReview, PilotTaskState::Cancelled, PilotTaskState::Superseded], true);
    }

    public function canBeCancelled(): bool
    {
        return ! $this->state->isClosed();
    }

    public function canBeRerun(): bool
    {
        return in_array($this->state, [PilotTaskState::Failed, PilotTaskState::NeedsReview, PilotTaskState::Cancelled], true);
    }

    /**
     * Stage timeline for the run page, derived from the state-change events.
     *
     * @return list<array{key: string, label: string, short: string, status: 'done'|'current'|'stopped'|'pending', at: \Carbon\CarbonInterface|null}>
     */
    public function progress(): array
    {
        $changes = $this->events->where('type', 'task_state_changed')->sortBy('id');
        $stageOf = function (?string $state): ?int {
            foreach (array_values(self::PROGRESS_STAGES) as $index => $stage) {
                foreach ($stage['states'] as $candidate) {
                    if ($candidate->value === $state) {
                        return $index;
                    }
                }
            }

            return null;
        };

        $reached = $stageOf($this->state->value);
        $stopped = $reached === null;
        if ($reached === null) {
            $reached = 0;
            foreach ($changes as $change) {
                $reached = $stageOf($change->status) ?? $reached;
            }
        }
        $finished = in_array($this->state, [PilotTaskState::ReadyForReview, PilotTaskState::Resolved], true);

        $timeline = [];
        foreach (array_values(self::PROGRESS_STAGES) as $index => $stage) {
            $states = array_map(fn (PilotTaskState $state): string => $state->value, $stage['states']);
            $first = $changes->first(fn (PilotEvent $event): bool => in_array($event->status, $states, true));
            $label = $stage['label'];
            $short = $stage['short'];
            if ($index === array_key_last(array_values(self::PROGRESS_STAGES)) && $this->state === PilotTaskState::Resolved) {
                $label = $short = 'Merged';
            }
            $timeline[] = [
                'key' => array_keys(self::PROGRESS_STAGES)[$index],
                'label' => $label,
                'short' => $short,
                'status' => match (true) {
                    $index < $reached, $index === $reached && $finished => 'done',
                    $index === $reached && $stopped => 'stopped',
                    $index === $reached => 'current',
                    default => 'pending',
                },
                'at' => $first->created_at ?? ($index === 0 ? $this->created_at : null),
            ];
        }

        return $timeline;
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

    /** Short title for run lists, e.g. "twig/twig + 7 more", led by the most severe package. */
    public function packageSummary(): string
    {
        $packages = $this->advisoryFindings()
            ->sortBy(fn (SecurityFinding $finding): string => (4 - $finding->severityRank()) . $finding->package)
            ->pluck('package')
            ->unique()
            ->values();

        $first = $packages->first();
        if (! is_string($first)) {
            return 'Security update';
        }

        return $packages->count() === 1 ? $first : $first . ' + ' . ($packages->count() - 1) . ' more';
    }

    /** Runs fix one ecosystem: npm/Yarn lockfiles or Composer. */
    public function fixesJavaScript(): bool
    {
        return $this->advisoryFindings()->contains(fn (SecurityFinding $finding): bool => $finding->isJavaScript());
    }

    /** @return array<string, int> severity => advisory count, most severe first */
    public function severityCounts(): array
    {
        return $this->advisoryFindings()
            ->sortByDesc(fn (SecurityFinding $finding): int => $finding->severityRank())
            ->countBy(fn (SecurityFinding $finding): string => $finding->normalisedSeverity())
            ->all();
    }

    /** critical, high, medium or low; null when no advisory is rated. */
    public function highestSeverity(): ?string
    {
        $finding = $this->advisoryFindings()
            ->filter(fn (SecurityFinding $finding): bool => $finding->severityRank() > 0)
            ->sortByDesc(fn (SecurityFinding $finding): int => $finding->severityRank())
            ->first();

        return $finding instanceof SecurityFinding ? $finding->normalisedSeverity() : null;
    }

    public function isUrgent(): bool
    {
        return in_array($this->highestSeverity(), ['critical', 'high'], true);
    }

    public function needsReviewReason(): ?string
    {
        $message = $this->needsReviewEvent()?->message;

        return is_string($message) && $message !== '' ? $message : null;
    }

    /** Blocked until someone else publishes a release, so there is nothing for the customer to fix. */
    public function awaitsRelease(): bool
    {
        $metadata = $this->state === PilotTaskState::NeedsReview ? $this->needsReviewEvent()?->metadata : null;

        return is_array($metadata) && ($metadata['awaiting_release'] ?? false) === true;
    }

    private function needsReviewEvent(): ?PilotEvent
    {
        return $this->events()
            ->where('type', 'task_state_changed')
            ->where('status', PilotTaskState::NeedsReview->value)
            ->latest('id')
            ->first();
    }

    /** @return list<string> */
    public function changedConfiguration(): array
    {
        $output = $this->validations()->where('type', 'config_export')->where('status', 'needs_review')->value('output')
            ?? $this->validations()->where('type', 'config_changes')->where('status', 'needs_review')->value('output');
        if (! is_string($output)) {
            return [];
        }

        // The first line is a human summary; the rest is one config name per line.
        return array_values(array_filter(array_map(trim(...), array_slice(explode("\n", $output), 1)), fn (string $line): bool => $line !== ''));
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

    /** @return list<string> */
    public function majorUpgrades(): array
    {
        $validation = $this->validations()->where('type', 'major_upgrade')->where('status', 'needs_review')->first();
        if (! $validation instanceof PilotValidationResult || blank($validation->output)) {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), explode("\n", (string) $validation->output))));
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

    /** @return Builder<self> */
    public static function working(): Builder
    {
        $states = array_filter(PilotTaskState::cases(), fn (PilotTaskState $state): bool => $state->isWorking());

        return self::query()->whereIn('state', array_map(fn (PilotTaskState $state): string => $state->value, array_values($states)));
    }
}
