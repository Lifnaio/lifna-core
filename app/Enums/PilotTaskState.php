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
