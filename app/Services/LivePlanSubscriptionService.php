<?php

namespace App\Services;

use App\Models\User;

class LivePlanSubscriptionService
{
    // Sites in the failed-payment ladder still hold a unit: dropping them would
    // stop invoicing the very debt the ladder is chasing.
    public const BILLABLE_STATUSES = ['active', 'past_due', 'restricted', 'suspended'];

    public function priceId(): ?string
    {
        $priceId = config('lifna.live_plan_stripe_price_id');

        return is_string($priceId) && $priceId !== '' ? $priceId : null;
    }

    public function isLinked(): bool
    {
        return $this->priceId() !== null;
    }

    public function billableSiteCount(User $user): int
    {
        return $user->sites()->whereIn('billing_status', self::BILLABLE_STATUSES)->count();
    }

    /**
     * Brings the Live plan quantity on the owner's Stripe subscription in line with their paid sites.
     * Returns false when nothing could be charged yet (no price configured, or no card for a first subscription).
     */
    public function sync(User $user): bool
    {
        $priceId = $this->priceId();
        if ($priceId === null) {
            return false;
        }

        $quantity = $this->billableSiteCount($user);
        $subscription = $user->subscription('default');

        if ($subscription === null || ! $user->subscribed('default')) {
            if ($quantity === 0 || ! $user->hasDefaultPaymentMethod()) {
                return false;
            }

            $user->newSubscription('default', $priceId)->quantity($quantity)->create();

            return true;
        }

        if ($subscription->hasPrice($priceId)) {
            if ($quantity > 0) {
                $subscription->updateQuantity($quantity, $priceId);
            } elseif ($subscription->items()->count() > 1) {
                $subscription->removePrice($priceId);
            } else {
                $subscription->cancel();
            }

            return true;
        }

        if ($quantity > 0) {
            $subscription->addPrice($priceId, $quantity);
        }

        return true;
    }

    public function syncQuietly(?User $user): void
    {
        if (! $user instanceof User) {
            return;
        }

        try {
            $this->sync($user);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
