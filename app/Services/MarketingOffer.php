<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Billing\PlanCatalogue;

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

    /** Companies whose terms ask for permission before their logo appears in marketing. Remove one here once it is given. */
    private const array NAME_ONLY = ['digitalocean', 'aws', 'google-cloud'];

    public function __construct(private readonly PlanCatalogue $catalogue) {}

    public function mayShowLogo(?string $brand): bool
    {
        return $brand !== null && ! in_array($brand, self::NAME_ONLY, true);
    }

    public function status(string $capability): string
    {
        return self::STATUS[$capability] ?? throw new \InvalidArgumentException("Unknown marketing capability {$capability}.");
    }

    public function pricesConfirmed(): bool
    {
        return $this->catalogue->pricesConfirmed();
    }

    /**
     * Structured offers for search engines, left out entirely until the prices are confirmed.
     *
     * @return list<array<string, string>>
     */
    public function structuredOffers(): array
    {
        $offers = [];
        foreach ($this->catalogue->onSale() as $plan) {
            if ($plan->pricePublished) {
                $offers[] = [
                    '@type' => 'Offer',
                    'name' => $plan->label,
                    'description' => $plan->serversLabel(),
                    'price' => number_format($plan->pricePence / 100, 2, '.', ''),
                    'priceCurrency' => $plan->currency,
                ];
            }
        }

        return $offers;
    }
}
