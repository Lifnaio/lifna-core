<?php

declare(strict_types=1);

namespace App\Enums;

/** Where a workspace stands with Lifna today. What each state allows is decided in WorkspaceBilling. */
enum WorkspaceBillingState: string
{
    /** Workspace billing is off on this install, or the owner is still on the older per-site plan. */
    case NotApplied = 'not_applied';
    case NoPlan = 'no_plan';
    case Trial = 'trial';
    case Active = 'active';
    /** A payment failed, or the plan or trial ended, less than the grace period ago. */
    case Grace = 'grace';
    case Paused = 'paused';
}
