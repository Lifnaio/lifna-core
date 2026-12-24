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
        // A customer's site keeps every environment on the one server picked for it (PodPlacementService::choose),
        // server roles are set by operators only, and only an admin can move an environment.
        'split_environments_across_servers' => 'planned',
        'customer_moves_site' => 'planned',
        'server_balancing' => 'planned',
        // Auto resize makes one server bigger; nothing adds servers yet.
        'multi_server_scaling' => 'planned',
        'dedicated_service_servers' => 'planned',
        // Today a passing security update merges on GitHub by itself (PreparePilotSecurityUpdateJob::ready).
        'person_approves_security_updates' => 'development',
        'previews_without_production_secrets' => 'development',
        'uptime_checks' => 'development',
        // Licensed and documented (docs/SELF-HOSTING.md), but with no tagged releases or simple installer yet.
        'self_hosted_core' => 'development',
        'browser_import' => 'planned',
        'other_git_hosts' => 'planned',
    ];

    // Used until config('lifna.plans') exists. No prices here: only the config may carry them.
    private const array PLANS = [
        'starter' => ['label' => 'Starter', 'production_sites' => 1],
        'team' => ['label' => 'Team', 'production_sites' => 5],
        'agency' => ['label' => 'Agency', 'production_sites' => 20],
    ];

    public const string PRICE_PENDING = 'Price to be confirmed';

    public function status(string $capability): string
    {
        return self::STATUS[$capability] ?? throw new \InvalidArgumentException("Unknown marketing capability {$capability}.");
    }

    public function pricesConfirmed(): bool
    {
        return config('lifna.plans.prices_confirmed', false) === true;
    }

    /** @return list<array{label: string, sites: int, price: string, pence: int|null}> */
    public function plans(): array
    {
        $tiers = config('lifna.plans.tiers');
        $plans = [];
        foreach (is_array($tiers) && $tiers !== [] ? $tiers : self::PLANS as $tier) {
            if (! is_array($tier)) {
                continue;
            }
            if (! is_string($tier['label'] ?? null)) {
                continue;
            }
            if (! is_int($tier['production_sites'] ?? null)) {
                continue;
            }
            $pence = $this->pricesConfirmed() && is_int($tier['price_pence'] ?? null) ? $tier['price_pence'] : null;
            $plans[] = [
                'label' => $tier['label'],
                'sites' => $tier['production_sites'],
                'price' => $pence === null ? self::PRICE_PENDING : '£' . str_replace('.00', '', number_format($pence / 100, 2)),
                'pence' => $pence,
            ];
        }

        return $plans;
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
