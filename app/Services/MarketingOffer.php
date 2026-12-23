<?php

declare(strict_types=1);

namespace App\Services;

/**
 * What the public pages may promise: plan prices and the state of each capability that isn't finished.
 * Every page reads them here, so a launch or a price change is one edit and no page is left behind.
 */
class MarketingOffer
{
    /**
     * Capabilities whose label will change. "available" means a customer can use it today on lifna-core main.
     */
    private const array STATUS = [
        'lifna_created_server' => 'available',
        'own_provider_account' => 'development',
        'own_server' => 'available',
        'aws' => 'planned',
        'google_cloud' => 'planned',
        // Today a passing security update merges on GitHub by itself (PreparePilotSecurityUpdateJob::ready).
        'person_approves_security_updates' => 'development',
        'previews_without_production_secrets' => 'development',
        'uptime_checks' => 'development',
        // Licensed and documented (docs/SELF-HOSTING.md), but with no tagged releases or simple installer yet.
        'self_hosted_core' => 'development',
        'browser_import' => 'planned',
        'other_git_hosts' => 'planned',
    ];

    public function __construct(private readonly WorkspacePlans $workspacePlans) {}

    public function status(string $capability): string
    {
        return self::STATUS[$capability] ?? throw new \InvalidArgumentException("Unknown marketing capability {$capability}.");
    }

    public function pricesConfirmed(): bool
    {
        return $this->workspacePlans->pricesConfirmed();
    }

    /** @return list<array{label: string, sites: int, price: string, pence: int|null}> */
    public function plans(): array
    {
        return array_map(fn (array $tier): array => [
            'label' => $tier['label'],
            'sites' => $tier['production_sites'],
            'price' => $tier['price'] ?? WorkspacePlans::PRICE_PENDING,
            'pence' => $tier['price'] === null ? null : $tier['price_pence'],
        ], $this->workspacePlans->tiers());
    }

    /**
     * Structured offers for search engines, left out entirely until the prices are confirmed.
     *
     * @return list<array<string, string>>
     */
    public function structuredOffers(): array
    {
        $offers = [];
        foreach ($this->plans() as $plan) {
            if ($plan['pence'] !== null) {
                $offers[] = [
                    '@type' => 'Offer',
                    'name' => $plan['label'],
                    'price' => number_format($plan['pence'] / 100, 2, '.', ''),
                    'priceCurrency' => config()->string('lifna.plans.currency', 'GBP'),
                ];
            }
        }

        return $offers;
    }
}
