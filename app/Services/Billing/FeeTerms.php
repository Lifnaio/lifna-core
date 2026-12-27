<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\WorkspaceBillingState;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Workspaces\WorkspaceBilling;

final readonly class FeeTerms
{
    public function __construct(
        public float $managementPercent,
        public int $managementMinimumPence,
        public float $coverMarginPercent,
    ) {}

    public static function defaults(): self
    {
        return new self(
            self::number('management_percent'),
            (int) self::number('management_minimum_pence'),
            self::number('cover_margin_percent'),
        );
    }

    public static function number(string $key): float
    {
        $value = config("lifna.server_billing.{$key}");

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /** While cover isn't offered nobody provides it, so it can't be turned on and isn't charged for. */
    public static function coverOffered(): bool
    {
        return (bool) config('lifna.server_billing.cover_offered', false);
    }

    /**
     * Terms for servers in a workspace on a plan. The plan pays for managing them, so there is no management fee
     * unless config says otherwise. Cover is still extra.
     */
    public static function forWorkspace(?Workspace $workspace, ?User $user = null): self
    {
        $terms = $user instanceof User ? self::for($user) : self::defaults();
        $waived = $workspace instanceof Workspace && ! config()->boolean('lifna.plans.management_fee', false)
            && app(WorkspaceBilling::class)->state($workspace) !== WorkspaceBillingState::NotApplied;

        return $waived ? $terms->withoutManagementFee() : $terms;
    }

    public function withoutManagementFee(): self
    {
        return new self(0.0, 0, $this->coverMarginPercent);
    }

    /**
     * The customer's negotiated terms, falling back to the global ones for anything they haven't agreed.
     */
    public static function for(User $user): self
    {
        $defaults = self::defaults();

        return new self(
            $user->management_fee_percent !== null ? (float) $user->management_fee_percent : $defaults->managementPercent,
            $user->management_fee_minimum_pence ?? $defaults->managementMinimumPence,
            $user->cover_margin_percent !== null ? (float) $user->cover_margin_percent : $defaults->coverMarginPercent,
        );
    }
}
