<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Services\Billing\FeeTerms;
use App\Services\Billing\ServerFeeCalculator;
use App\Services\Demo\DemoMode;
use App\Services\ExchangeRates;

/**
 * What can be ordered at each provider, with the provider's own monthly cost and the price a
 * customer pays Lifna for it as a dedicated server: that cost plus the management fee.
 */
class ServerCatalogue
{
    // Providers in the order picker. Adding one means a ServerProvider driver, an entry here and one
    // in PodHostService::providerFor().
    public const PROVIDERS = [
        'hetzner' => ['label' => 'Hetzner Cloud', 'icon' => 'lucide:cloud', 'blurb' => 'Low-cost, fast servers in Germany, Finland and the US.', 'driver' => HetznerCloudProvider::class],
        'digitalocean' => ['label' => 'DigitalOcean', 'icon' => 'lucide:droplet', 'blurb' => 'Droplets in London, Amsterdam, Frankfurt, New York and more.', 'driver' => DigitalOceanProvider::class],
        'ovhcloud' => ['label' => 'OVHcloud', 'icon' => 'lucide:server', 'blurb' => 'Public Cloud servers in London, France, Germany, Poland, Canada and more.', 'driver' => OvhCloudProvider::class],
    ];

    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly ServerFeeCalculator $fees,
    ) {}

    /** @return array<string, array{label: string, icon: string, blurb: string, available: bool}> */
    public function providers(): array
    {
        $providers = [];
        foreach (self::PROVIDERS as $key => $provider) {
            $providers[$key] = [
                'label' => $provider['label'],
                'icon' => $provider['icon'],
                'blurb' => $provider['blurb'],
                'available' => $this->driver($key)->configured(),
            ];
        }

        return $providers;
    }

    /**
     * The providers a customer may order from. The others keep working for admins and for servers already there.
     *
     * @return array<string, array{label: string, icon: string, blurb: string, available: bool}>
     */
    public function customerProviders(): array
    {
        return array_filter($this->providers(), fn (string $key): bool => in_array($key, config()->array('lifna.dedicated.customer_providers'), true), ARRAY_FILTER_USE_KEY);
    }

    /** A demo has no provider to order from, so there its simulated server stands in for one. */
    public function customersMayConnect(): bool
    {
        if (DemoMode::enabled()) {
            return true;
        }

        return in_array('manual', config()->array('lifna.dedicated.customer_providers'), true);
    }

    /** @return list<string> */
    public function customerChoices(): array
    {
        return [...($this->customersMayConnect() ? ['manual'] : []), ...array_keys($this->customerProviders())];
    }

    public function driver(string $provider): ServerProvider
    {
        $class = self::PROVIDERS[$provider]['driver'] ?? null;
        if ($class === null) {
            throw new ServerProviderException("Unknown provider {$provider}.");
        }

        return app($class);
    }

    public function available(string $provider): bool
    {
        return $this->providers()[$provider]['available'] ?? false;
    }

    /**
     * Regions and sizes on offer. Sizes are x86 machines with at least 4 GB of memory, cheapest first;
     * prices are in pence per month, keyed by region, and include the provider's backups, IPv4 address and VAT.
     *
     * @return array{regions: list<array{name: string, city: string, country: string}>, sizes: list<array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, cost_pence: array<string, int>, provider_cost: array<string, array{minor: int, currency: string}>, price_pence: array<string, int>, cost_breakdown: array<string, array{server: int, backups: int}>, price_breakdown: array<string, array{server: int, backups: int, management: int}>}>}
     *
     * @throws ServerProviderException
     */
    public function options(string $provider, ?FeeTerms $terms = null): array
    {
        if (! $this->available($provider)) {
            throw new ServerProviderException(($this->providers()[$provider]['label'] ?? $provider) . ' is not available yet.');
        }

        $terms ??= FeeTerms::defaults();
        $catalogue = $this->driver($provider)->catalogue();
        $sizes = [];
        foreach ($catalogue['server_types'] as $type) {
            $currency = match (true) {
                isset($type['monthly_usd']) => 'USD',
                isset($type['monthly_gbp']) => 'GBP',
                default => 'EUR',
            };
            $prices = $type['monthly_usd'] ?? $type['monthly_gbp'] ?? $type['monthly_eur'] ?? [];
            $rate = $this->rates->toGbp($currency);
            // Lifna can't reclaim the VAT providers charge it, so that is part of what a server costs.
            $vatPercent = config('lifna.dedicated.provider_vat_percent');
            $vat = 1 + (is_numeric($vatPercent) ? max(0.0, (float) $vatPercent) : 0.0) / 100;
            $ipv4 = $this->ipv4Monthly($provider);
            if ($type['architecture'] !== 'x86') {
                continue;
            }
            if ($type['memory_gb'] < 4) {
                continue;
            }
            if ($prices === []) {
                continue;
            }
            $cost = $costBreakdown = $priceBreakdown = $providerCost = [];
            foreach ($prices as $region => $price) {
                $list = (float) str_replace(',', '', $price) * 100;
                $serverMinor = ($list + $ipv4 * 100) * $vat;
                $backupsMinor = $vat * (isset($type['monthly_backups'])
                    ? (config('lifna.dedicated.provider_backups') ? ($type['monthly_backups'][$region] ?? 0) * 100 : 0)
                    : $list * $this->backupSurchargePercent($provider) / 100);
                $providerCost[$region] = ['minor' => (int) round($serverMinor + $backupsMinor), 'currency' => $currency];
                $server = (int) round($serverMinor * $rate);
                $backups = (int) round($backupsMinor * $rate);
                $cost[$region] = $server + $backups;
                $costBreakdown[$region] = ['server' => $server, 'backups' => $backups];
                $priceBreakdown[$region] = $this->priceBreakdown($server, $backups, $terms);
            }
            $sizes[] = [
                'name' => $type['name'],
                'label' => $type['label'] ?? strtoupper($type['name']),
                'family' => $type['family'] ?? 'Shared vCPU',
                'cores' => $type['cores'],
                'memory_gb' => $type['memory_gb'],
                'disk_gb' => $type['disk_gb'],
                'cost_pence' => $cost,
                'provider_cost' => $providerCost,
                'price_pence' => array_map(fn (int $pence): int => $this->customerPrice($pence, $terms), $cost),
                'cost_breakdown' => $costBreakdown,
                'price_breakdown' => $priceBreakdown,
            ];
        }
        usort($sizes, fn (array $a, array $b): int => (min([PHP_INT_MAX, ...$a['cost_pence']]) <=> min([PHP_INT_MAX, ...$b['cost_pence']])) ?: ($a['cores'] <=> $b['cores']));

        $offered = array_unique(array_merge(...array_map(fn (array $size): array => array_keys($size['cost_pence']), $sizes ?: [['cost_pence' => []]])));
        $regions = array_values(array_filter($catalogue['locations'], fn (array $location): bool => in_array($location['name'], $offered, true)));

        return ['regions' => $regions, 'sizes' => $sizes];
    }

    /**
     * Everything the order form needs: every provider, or only those open to customers, and the regions and
     * sizes of those that can be ordered. A provider that can't be reached is left out with its error, so the form still renders.
     *
     * @return array{providers: array<string, array{label: string, icon: string, blurb: string, available: bool}>, options: array<string, array{regions: list<array{name: string, city: string, country: string}>, sizes: list<array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, cost_pence: array<string, int>, provider_cost: array<string, array{minor: int, currency: string}>, price_pence: array<string, int>, cost_breakdown: array<string, array{server: int, backups: int}>, price_breakdown: array<string, array{server: int, backups: int, management: int}>}>}>, catalogueError: ?string, defaults: array<string, array{location: mixed, server_type: mixed}>}
     */
    public function orderForm(?FeeTerms $terms = null, bool $forCustomer = false): array
    {
        $providers = $forCustomer ? $this->customerProviders() : $this->providers();
        $options = [];
        $error = null;
        foreach ($providers as $key => $provider) {
            if (! $provider['available']) {
                continue;
            }
            try {
                $options[$key] = $this->options($key, $terms);
            } catch (ServerProviderException $e) {
                $error = $e->getMessage();
            }
        }

        return ['providers' => $providers, 'options' => $options, 'catalogueError' => $error, 'defaults' => [
            'hetzner' => ['location' => config('lifna.hetzner.default_location'), 'server_type' => config('lifna.hetzner.default_server_type')],
            'digitalocean' => ['location' => config('lifna.digitalocean.default_region'), 'server_type' => config('lifna.digitalocean.default_size')],
            'ovhcloud' => ['location' => config('lifna.ovhcloud.default_region'), 'server_type' => config('lifna.ovhcloud.default_size')],
        ]];
    }

    /**
     * The monthly price a customer pays for a size in a region, or null when it isn't offered there.
     *
     * @throws ServerProviderException
     */
    public function quote(string $provider, string $size, string $region, ?FeeTerms $terms = null): ?int
    {
        foreach ($this->options($provider, $terms)['sizes'] as $option) {
            if ($option['name'] === $size) {
                return $option['price_pence'][$region] ?? null;
            }
        }

        return null;
    }

    /**
     * What the provider charges for a size in a region each month, with backups, IPv4 and VAT, in its own currency.
     *
     * @return array{minor: int, currency: string}|null
     *
     * @throws ServerProviderException
     */
    public function providerCost(string $provider, string $size, string $region): ?array
    {
        foreach ($this->options($provider)['sizes'] as $option) {
            if ($option['name'] === $size) {
                return $option['provider_cost'][$region] ?? null;
            }
        }

        return null;
    }

    /** What a provider bills for the server's IPv4 address on top of the server, in its own currency. */
    private function ipv4Monthly(string $provider): float
    {
        $price = config("lifna.dedicated.ipv4_monthly.{$provider}");

        return is_numeric($price) ? (float) $price : 0.0;
    }

    public function backupSurchargePercent(string $provider): int
    {
        if (! config('lifna.dedicated.provider_backups')) {
            return 0;
        }
        $percent = config("lifna.dedicated.backup_surcharge_percent.{$provider}");

        return is_numeric($percent) ? (int) $percent : 0;
    }

    /**
     * What the customer's monthly price is made of: the server and backups at cost, and Lifna's
     * management fee on top. The invoice converts at the rate on the day it's raised, so this is an estimate.
     *
     * @return array{server: int, backups: int, management: int}
     */
    public function priceBreakdown(int $serverCostPence, int $backupCostPence, ?FeeTerms $terms = null): array
    {
        return [
            'server' => $serverCostPence,
            'backups' => $backupCostPence,
            'management' => $this->fees->managementFee($serverCostPence + $backupCostPence, $terms ?? FeeTerms::defaults())['fee_pence'],
        ];
    }

    public function customerPrice(int $costPence, ?FeeTerms $terms = null): int
    {
        return $costPence + $this->fees->managementFee($costPence, $terms ?? FeeTerms::defaults())['fee_pence'];
    }
}
