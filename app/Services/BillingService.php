<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class BillingService
{
    public const BASE_PRICE_PENCE = 2500; // £25/month

    public function activateBilling(Site $site, User $user): void
    {
        if (in_array($site->billing_status, ['active', 'exempt'], true)) {
            return;
        }

        if ($user->isBillingExempt()) {
            $site->update([
                'billing_status' => 'exempt',
                'billing_started_at' => null,
                'payment_failed_at' => null,
            ]);

            Log::info("Billing exemption applied for site {$site->slug}");

            return;
        }

        $price = $this->getSitePrice($site);

        try {
            if (! $user->hasStripeId()) {
                $user->createAsStripeCustomer();
            }

            // In test mode, use a price ID from Stripe dashboard
            // For MVP: record intent, real subscription created when PM added
            $site->update([
                'billing_status' => 'active',
                'billing_started_at' => now(),
            ]);

            Log::info("Billing activated for site {$site->slug}, price: {$price}p/month");
        } catch (\Exception $e) {
            Log::error("Billing activation failed for site {$site->slug}: " . $e->getMessage());
            throw $e;
        }
    }

    public function getSitePrice(Site $site): int
    {
        if ($site->isBillingExempt()) {
            return 0;
        }

        if ($site->agency_markup) {
            return $site->agency_markup['price_pence'] ?? self::BASE_PRICE_PENCE;
        }

        return self::BASE_PRICE_PENCE;
    }

    public function getMarkup(Site $site): int
    {
        if ($site->agency_markup) {
            return $site->agency_markup['markup_pence'] ?? 0;
        }

        return 0;
    }

    /**
     * @return array{enabled: bool, exempt: bool, bandwidth_bytes: int, bandwidth_gb: float, included_gb: int, billable_gb: int, price_pence_per_gb: int, overage_pence: int}
     */
    public function getCdnBillingEstimate(Site $site): array
    {
        $bandwidthBytes = (int) ($site->currentUsage?->bandwidth_bytes ?? 0);
        $bandwidthGb = $bandwidthBytes / 1024 / 1024 / 1024;
        $includedGb = max(0, (int) config('lifna.bunny.included_bandwidth_gb', 100));
        $pricePence = max(0, (int) config('lifna.bunny.overage_price_pence_per_gb', 5));
        $exempt = $site->isBillingExempt();
        $billableGb = $exempt ? 0 : (int) ceil(max(0, $bandwidthGb - $includedGb));

        return [
            'enabled' => $site->hasBunnyCdn(),
            'exempt' => $exempt,
            'bandwidth_bytes' => $bandwidthBytes,
            'bandwidth_gb' => round($bandwidthGb, 2),
            'included_gb' => $includedGb,
            'billable_gb' => $billableGb,
            'price_pence_per_gb' => $pricePence,
            'overage_pence' => $billableGb * $pricePence,
        ];
    }

    public function syncCdnOverageUsage(Site $site): bool
    {
        $priceId = config('lifna.bunny.overage_stripe_price_id');
        if (! $site->hasBunnyCdn() || $site->isBillingExempt() || ! $priceId || ! $site->user?->subscribed('default')) {
            return true;
        }

        $estimate = $this->getCdnBillingEstimate($site);

        try {
            $subscription = $site->user->subscription('default');
            if (! $subscription->hasPrice($priceId)) {
                if ($estimate['billable_gb'] === 0) {
                    return true;
                }

                $subscription->addMeteredPrice($priceId);
            }

            $subscription->reportUsageFor($priceId, $estimate['billable_gb'], now()->startOfMonth());

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public function checkBillingRequired(Site $site): bool
    {
        if ($site->isBillingExempt()) {
            return false;
        }

        // Billing required if custom domain set or trial expired
        if ($site->custom_domain && ! $site->hasActiveBillingEntitlement()) {
            return true;
        }
        if (! $site->isInTrialPeriod() && $site->billing_status === 'free') {
            return true;
        }

        return false;
    }

    public function markBillingRequired(Site $site): void
    {
        $site->update(['status' => 'billing_required']);
    }
}
