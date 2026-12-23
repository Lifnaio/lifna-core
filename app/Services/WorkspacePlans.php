<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The flat workspace plans (Starter, Team, Agency) sold by number of production sites. Servers are
 * paid separately at the provider's price. The public pages, the app and the Stripe catalogue all read
 * the plans here. Until prices are confirmed in config, a price is never shown and no plan can be
 * bought; existing per-site subscriptions carry on unchanged.
 *
 * @phpstan-type Tier array{key: string, label: string, production_sites: int, price_pence: int, price: string|null, price_label: string, stripe_price_id: string|null, purchasable: bool}
 */
class WorkspacePlans
{
    public const string PRICE_PENDING = 'Price to be confirmed';

    public function pricesConfirmed(): bool
    {
        return config()->boolean('lifna.plans.prices_confirmed');
    }

    /** @return list<Tier> */
    public function tiers(): array
    {
        $confirmed = $this->pricesConfirmed();
        $tiers = [];
        foreach ((array) config('lifna.plans.tiers', []) as $key => $tier) {
            if (! is_array($tier)) {
                continue;
            }
            $pence = is_numeric($tier['price_pence'] ?? null) ? (int) $tier['price_pence'] : 0;
            // A plan with no amount set must not go out as free.
            $price = $confirmed && $pence > 0 ? '£' . str_replace('.00', '', number_format($pence / 100, 2)) : null;
            $stripePrice = $tier['stripe_price_id'] ?? null;
            $stripePrice = is_string($stripePrice) && $stripePrice !== '' ? $stripePrice : null;
            $tiers[] = [
                'key' => (string) $key,
                'label' => is_string($tier['label'] ?? null) ? $tier['label'] : ucfirst((string) $key),
                'production_sites' => is_numeric($tier['production_sites'] ?? null) ? (int) $tier['production_sites'] : 0,
                'price_pence' => $pence,
                'price' => $price,
                'price_label' => $price === null ? self::PRICE_PENDING : $price . ' a month',
                'stripe_price_id' => $stripePrice,
                'purchasable' => $price !== null && $stripePrice !== null,
            ];
        }

        return $tiers;
    }

    /** The lowest price on offer, such as "£9", or null while no price may be shown. */
    public function startingPrice(): ?string
    {
        $priced = array_filter($this->tiers(), fn (array $tier): bool => $tier['price'] !== null);

        return collect($priced)->sortBy('price_pence')->first()['price'] ?? null;
    }

    /**
     * The smallest plan that covers this many production sites, or null when even the largest is too small.
     *
     * @return Tier|null
     */
    public function recommendedFor(int $productionSites): ?array
    {
        foreach ($this->tiers() as $tier) {
            if ($tier['production_sites'] >= max(1, $productionSites)) {
                return $tier;
            }
        }

        return null;
    }
}
