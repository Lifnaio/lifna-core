<?php

declare(strict_types=1);

namespace App\Services\Billing;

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

    public function launchOffPence(): int
    {
        return $this->launchPence === null ? 0 : $this->pricePence - $this->launchPence;
    }

    public function serversLabel(): string
    {
        return $this->servers === 1 ? 'One managed server' : "Up to {$this->servers} managed servers";
    }

    public function purchasable(): bool
    {
        return $this->available && $this->pricePublished && $this->stripePriceId !== null;
    }

    public function usesStripePrice(string $priceId): bool
    {
        return $priceId === $this->stripePriceId || in_array($priceId, $this->previousStripePriceIds, true);
    }
}
