<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The flat workspace plans (Starter, Team, Agency) sold by number of production sites. Servers are
 * paid separately at the provider's price. Until prices are confirmed in config, a price is never
 * shown and no plan can be bought; existing per-site subscriptions carry on unchanged.
 *
 * @phpstan-type Tier array{key: string, label: string, production_sites: int, price_pence: int, price_label: string, purchasable: bool}
 */
class WorkspacePlans
{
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
            $price = is_numeric($tier['price_pence'] ?? null) ? (int) $tier['price_pence'] : 0;
            $tiers[] = [
                'key' => (string) $key,
                'label' => is_string($tier['label'] ?? null) ? $tier['label'] : ucfirst((string) $key),
                'production_sites' => is_numeric($tier['production_sites'] ?? null) ? (int) $tier['production_sites'] : 0,
                'price_pence' => $price,
                'price_label' => $confirmed ? '£' . number_format($price / 100, 0) . ' a month' : 'Price to be confirmed',
                'purchasable' => $confirmed && filled($tier['stripe_price_id'] ?? null),
            ];
        }

        return $tiers;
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
