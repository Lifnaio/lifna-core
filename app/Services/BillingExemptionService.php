<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BillingExemptionService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly LivePlanSubscriptionService $livePlan,
    ) {}

    public function set(Site $site, bool $exempt): void
    {
        if ($exempt === $site->isBillingExempt()) {
            return;
        }

        DB::transaction(function () use ($site, $exempt): void {
            if ($exempt) {
                $site->update([
                    'billing_status' => 'exempt',
                    'billing_started_at' => null,
                    'payment_failed_at' => null,
                ]);

                if ($site->status === 'billing_required') {
                    $site->update(['status' => 'active']);
                }

                return;
            }

            // A shared site whose server was handed to its owner has no per-site plan to go back to either.
            if ($site->hosting === 'dedicated' || $site->runsOnOwnServer()) {
                $site->update(['billing_status' => 'server']);

                return;
            }

            $site->update([
                'billing_status' => 'free',
                'trial_ends_at' => $site->trial_ends_at ?? now(),
            ]);

            if ($this->billing->checkBillingRequired($site->fresh())) {
                $site->update(['status' => 'billing_required']);
            }
        });

        $this->livePlan->syncQuietly($site->user instanceof User ? $site->user : null);
    }
}
