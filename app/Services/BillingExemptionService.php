<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BillingExemptionService
{
    public function set(User $user, bool $exempt): void
    {
        DB::transaction(function () use ($user, $exempt): void {
            $user->forceFill(['billing_exempt' => $exempt])->save();

            if ($exempt) {
                $user->sites()
                    ->where('billing_status', '!=', 'exempt')
                    ->update([
                        'billing_status' => 'exempt',
                        'billing_started_at' => null,
                        'payment_failed_at' => null,
                    ]);

                return;
            }

            $user->sites()
                ->where('billing_status', 'exempt')
                ->get()
                ->each(function (Site $site): void {
                    $site->update([
                        'billing_status' => 'free',
                        'trial_ends_at' => $site->trial_ends_at ?? now(),
                    ]);

                    if (app(BillingService::class)->checkBillingRequired($site->fresh(['user']))) {
                        $site->update(['status' => 'billing_required']);
                    }
                });
        });
    }
}
