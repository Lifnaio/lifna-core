<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingInterval;

/** One workspace plan as it is sold today. What a customer actually pays is on their subscription. */
final readonly class Plan
{
    public const string PRICE_PENDING = 'Price to be confirmed';

    /** @param  list<string>  $previousStripePriceIds */
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public string $currency,
        public int $pricePence,
        public int $servers,
        public bool $available,
        public bool $pricePublished,
        public ?string $stripeProductId = null,
        public ?string $stripePriceId = null,
        public array $previousStripePriceIds = [],
        /** What a new customer pays for the launch months, or null when there is no launch price. */
        public ?int $launchPence = null,
        /** What a whole year costs, or null when the plan is only sold monthly. */
        public ?int $yearlyPence = null,
        public ?string $yearlyStripePriceId = null,
    ) {}

    /** "£10", or null while no price may be shown. */
    public function price(): ?string
    {
        return $this->pricePublished ? Money::short($this->pricePence) : null;
    }

    public function priceLabel(): string
    {
        $price = $this->price();

        return $price === null ? self::PRICE_PENDING : $price . ' a month';
    }

    /** The launch price is for monthly payments: paying yearly is a saving of its own. */
    public function launchOffPence(BillingInterval $interval = BillingInterval::Month): int
    {
        return $this->launchPence === null || $interval === BillingInterval::Year ? 0 : $this->pricePence - $this->launchPence;
    }

    /** Nothing about paying yearly is shown until it can be bought, so no page offers a price checkout would refuse. */
    public function soldYearly(): bool
    {
        return $this->available && $this->pricePublished && $this->yearlyPence !== null && $this->yearlyStripePriceId !== null;
    }

    public function yearlySavingPence(): int
    {
        return $this->yearlyPence === null ? 0 : max(0, $this->pricePence * 12 - $this->yearlyPence);
    }

    public function pence(BillingInterval $interval): int
    {
        return $interval === BillingInterval::Year ? $this->yearlyPence ?? $this->pricePence * 12 : $this->pricePence;
    }

    public function stripePrice(BillingInterval $interval): ?string
    {
        return $interval === BillingInterval::Year ? $this->yearlyStripePriceId : $this->stripePriceId;
    }

    public function serversLabel(): string
    {
        return $this->servers === 1 ? 'One server' : "Up to {$this->servers} servers";
    }

    /** Null for an earlier price, whose interval only Stripe knows. */
    public function intervalOf(string $priceId): ?BillingInterval
    {
        return match ($priceId) {
            $this->stripePriceId => BillingInterval::Month,
            $this->yearlyStripePriceId => BillingInterval::Year,
            default => null,
        };
    }

    public function purchasable(BillingInterval $interval = BillingInterval::Month): bool
    {
        return $interval === BillingInterval::Year ? $this->soldYearly() : $this->available && $this->pricePublished && $this->stripePriceId !== null;
    }

    public function usesStripePrice(string $priceId): bool
    {
        return in_array($priceId, [$this->stripePriceId, $this->yearlyStripePriceId], true) || in_array($priceId, $this->previousStripePriceIds, true);
    }
}
