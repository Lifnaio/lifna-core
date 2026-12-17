<?php

declare(strict_types=1);

namespace App\Enums;

enum PilotTaskState: string
{
    case Detected = 'detected';
    case Planning = 'planning';
    case BranchCreated = 'branch_created';
    case UpdateApplied = 'update_applied';
    case EnvironmentBuilding = 'environment_building';
    case Testing = 'testing';
    case CiPending = 'ci_pending';
    case ReadyForReview = 'ready_for_review';
    case NeedsReview = 'needs_review';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Resolved = 'resolved';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Detected => 'Queued',
            self::BranchCreated => 'Branch created',
            self::UpdateApplied => 'Updating packages',
            self::EnvironmentBuilding => 'Building preview',
            self::Testing => 'Validating',
            self::CiPending => 'Waiting for CI',
            self::ReadyForReview => 'Ready for review',
            self::NeedsReview => 'Needs attention',
            self::Failed => 'Retrying',
            self::Resolved => 'Merged',
            default => str($this->value)->headline()->toString(),
        };
    }

    /** Badge tone for the x-badge component. */
    public function tone(): string
    {
        return match ($this) {
            self::ReadyForReview, self::Resolved => 'success',
            self::NeedsReview => 'danger',
            self::Failed => 'warning',
            self::Cancelled, self::Superseded => 'neutral',
            default => 'purple',
        };
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Cancelled, self::Superseded, self::Resolved], true);
    }

    /** The run is still building, testing or repairing its preview, so the preview must not restart under it. */
    public function isWorking(): bool
    {
        return ! $this->isClosed() && ! in_array($this, [self::ReadyForReview, self::NeedsReview], true);
    }

    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return true;
        }

        if (in_array($next, [self::NeedsReview, self::Failed, self::Cancelled, self::Superseded], true)) {
            return ! in_array($this, [self::Resolved, self::Cancelled, self::Superseded], true);
        }

        return match ($this) {
            self::Detected, self::Failed => $next === self::Planning,
            self::Planning => $next === self::BranchCreated,
            self::BranchCreated => $next === self::UpdateApplied,
            self::UpdateApplied => $next === self::EnvironmentBuilding,
            self::EnvironmentBuilding => $next === self::Testing,
            self::Testing => in_array($next, [self::CiPending, self::ReadyForReview], true),
            self::CiPending => $next === self::ReadyForReview,
            self::ReadyForReview => $next === self::Resolved,
            default => false,
        };
    }
}
