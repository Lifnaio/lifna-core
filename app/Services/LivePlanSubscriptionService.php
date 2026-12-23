<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use Laravel\Cashier\Cashier;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

class LivePlanSubscriptionService
{
    public function __construct(private readonly BillingDealResolver $deals) {}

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

            $builder = $user->newSubscription('default', $priceId)->quantity($quantity);
            $couponId = $this->couponFor($this->monthlyDiscountPence($user));
            if ($couponId !== null) {
                $builder->withCoupon($couponId);
            }
            $builder->create();
            $user->forceFill(['live_plan_coupon_id' => $couponId])->save();

            return true;
        }

        if ($subscription->hasPrice($priceId)) {
            if ($quantity > 0) {
                $subscription->updateQuantity($quantity, $priceId);
            } elseif ($subscription->items()->count() > 1) {
                $subscription->removePrice($priceId);
            } else {
                $subscription->cancel();
                $user->forceFill(['live_plan_coupon_id' => null])->save();

                return true;
            }

            $this->syncDiscount($user);

            return true;
        }

        if ($quantity > 0) {
            $subscription->addPrice($priceId, $quantity);
        }

        $this->syncDiscount($user);

        return true;
    }

    /**
     * The total taken off the owner's Live plan each month by the discounts on their paid sites.
     */
    public function monthlyDiscountPence(User $user): int
    {
        $price = config()->integer('lifna.base_price_pence', 2500);

        return $user->sites()->with('agency')->whereIn('billing_status', self::BILLABLE_STATUSES)->get()
            ->reduce(fn (int $sum, Site $site): int => $sum + $this->deals->monthlyDiscountPence($site, $price), 0);
    }

    /**
     * Puts the sum of the owner's site discounts on their subscription as one amount-off coupon.
     * Lifna works out the amount because every site shares one Stripe line, so a coupon can't target a single site.
     */
    public function syncDiscount(User $user): void
    {
        $subscription = $user->subscription('default');
        if ($subscription === null || ! $user->subscribed('default')) {
            return;
        }

        $couponId = $this->couponFor($this->monthlyDiscountPence($user));
        if ($couponId === $user->live_plan_coupon_id) {
            return;
        }

        $this->stripe()->subscriptions->update($subscription->stripe_id, [
            'discounts' => $couponId !== null ? [['coupon' => $couponId]] : '',
        ]);
        $user->forceFill(['live_plan_coupon_id' => $couponId])->save();
    }

    // Coupons can't be edited, so there is one per amount, shared by every customer on that amount.
    private function couponFor(int $pence): ?string
    {
        if ($pence <= 0) {
            return null;
        }

        $id = "lifna_discount_{$pence}_gbp";

        try {
            return $this->stripe()->coupons->retrieve($id)->id;
        } catch (InvalidRequestException $e) {
            if ($e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }
        }

        return $this->stripe()->coupons->create([
            'id' => $id,
            'name' => 'Lifna discount',
            'amount_off' => $pence,
            'currency' => 'gbp',
            'duration' => 'forever',
        ])->id;
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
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
