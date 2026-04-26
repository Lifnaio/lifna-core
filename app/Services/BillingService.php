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
        if ($site->billing_status === 'active') {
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

    public function checkBillingRequired(Site $site): bool
    {
        // Billing required if custom domain set or trial expired
        if ($site->custom_domain && $site->billing_status !== 'active') {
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
