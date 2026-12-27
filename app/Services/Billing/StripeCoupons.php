<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingInterval;
use App\Models\BillingDeal;
use Laravel\Cashier\Cashier;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/** Coupons can't be edited in Stripe, so there is one per amount or percentage, shared by every customer who has it. */
class StripeCoupons
{
    /** The id a deal's coupon has, worked out here so nothing needs asking when it hasn't changed. */
    public static function idFor(BillingDeal $deal, BillingInterval $interval = BillingInterval::Month): ?string
    {
        return match ($deal->kind) {
            BillingDeal::KIND_FREE => 'lifna_percent_100',
            BillingDeal::KIND_PERCENT => 'lifna_percent_' . str_replace('.', '_', rtrim(rtrim(number_format((float) $deal->percent_off, 2, '.', ''), '0'), '.')),
            BillingDeal::KIND_FIXED => self::amountId((int) $deal->amount_off_pence * $interval->months()),
            default => null,
        };
    }

    public function forDeal(?BillingDeal $deal, BillingInterval $interval = BillingInterval::Month): ?string
    {
        $id = $deal instanceof BillingDeal ? self::idFor($deal, $interval) : null;
        if ($id === null || ! $deal instanceof BillingDeal) {
            return null;
        }

        return $deal->kind === BillingDeal::KIND_FIXED
            ? $this->amountOff((int) $deal->amount_off_pence * $interval->months())
            : $this->findOrCreate($id, ['percent_off' => $deal->isFree() ? 100.0 : (float) $deal->percent_off]);
    }

    public function amountOff(int $pence): ?string
    {
        return $pence > 0 ? $this->findOrCreate(self::amountId($pence), ['amount_off' => $pence, 'currency' => 'gbp']) : null;
    }

    /**
     * The launch price as an amount off one plan. It is tied to the plan's Stripe product, so a move to another plan
     * takes that plan's own amount instead, and it ends by itself after this many monthly payments.
     */
    public function forLaunch(Plan $plan, int $months): string
    {
        $stripe = $this->stripe();
        $product = $plan->stripeProductId ?? $stripe->prices->retrieve((string) $plan->stripePriceId)->product;
        $product = is_string($product) ? $product : $product->id;

        return $this->findOrCreate("lifna_launch_{$plan->launchOffPence()}_gbp_{$months}m_{$product}", [
            'amount_off' => $plan->launchOffPence(), 'currency' => 'gbp', 'name' => 'Launch price',
            'duration' => 'repeating', 'duration_in_months' => $months, 'applies_to' => ['products' => [$product]],
        ]);
    }

    private static function amountId(int $pence): string
    {
        return "lifna_discount_{$pence}_gbp";
    }

    /** @param  array{percent_off: float}|array{amount_off: int, currency: string, name?: string, duration?: string, duration_in_months?: int, applies_to?: array{products: list<string>}}  $terms */
    private function findOrCreate(string $id, array $terms): string
    {
        $stripe = $this->stripe();
        try {
            return $stripe->coupons->retrieve($id)->id;
        } catch (InvalidRequestException $e) {
            if ($e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }
        }

        return $stripe->coupons->create(['id' => $id, 'name' => 'Lifna discount', ...$terms] + ['duration' => 'forever'])->id;
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
    }
}
