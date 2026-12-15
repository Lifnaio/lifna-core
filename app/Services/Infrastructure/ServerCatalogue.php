<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Services\ExchangeRates;

/**
 * What can be ordered at each provider, with the provider's own monthly cost and the price a
 * customer pays Lifna for it as a dedicated server.
 */
class ServerCatalogue
{
    // Providers in the order picker. Adding one means a ServerProvider driver, an entry here and one
    // in PodHostService::providerFor().
    public const PROVIDERS = [
        'hetzner' => ['label' => 'Hetzner Cloud', 'icon' => 'lucide:cloud', 'blurb' => 'Low-cost, fast servers in Germany, Finland and the US.', 'driver' => HetznerCloudProvider::class],
        'digitalocean' => ['label' => 'DigitalOcean', 'icon' => 'lucide:droplet', 'blurb' => 'Droplets in London, Amsterdam, Frankfurt, New York and more.', 'driver' => DigitalOceanProvider::class],
    ];

    public function __construct(private readonly ExchangeRates $rates) {}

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
     * prices are in pence per month, keyed by region, and include the provider's backups.
     *
     * @return array{regions: list<array{name: string, city: string, country: string}>, sizes: list<array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, cost_pence: array<string, int>, price_pence: array<string, int>, cost_breakdown: array<string, array{server: int, backups: int}>, price_breakdown: array<string, array{server: int, backups: int, management: int}>}>}
     *
     * @throws ServerProviderException
     */
    public function options(string $provider): array
    {
        if (! $this->available($provider)) {
            throw new ServerProviderException(($this->providers()[$provider]['label'] ?? $provider) . ' is not available yet.');
        }

        $catalogue = $this->driver($provider)->catalogue();
        $sizes = [];
        foreach ($catalogue['server_types'] as $type) {
            if (isset($type['monthly_usd'])) {
                $prices = $type['monthly_usd'];
                $rate = $this->rates->toGbp('USD');
            } else {
                $prices = $type['monthly_eur'] ?? [];
                $rate = $this->rates->toGbp('EUR');
            }
            if ($type['architecture'] !== 'x86') {
                continue;
            }
            if ($type['memory_gb'] < 4) {
                continue;
            }
            if ($prices === []) {
                continue;
            }
            $cost = $costBreakdown = $priceBreakdown = [];
            foreach ($prices as $region => $price) {
                $server = (int) round((float) str_replace(',', '', $price) * $rate * 100);
                $backups = (int) round($server * $this->backupSurchargePercent($provider) / 100);
                $cost[$region] = $server + $backups;
                $costBreakdown[$region] = ['server' => $server, 'backups' => $backups];
                $priceBreakdown[$region] = $this->priceBreakdown($server, $backups);
            }
            $sizes[] = [
                'name' => $type['name'],
                'label' => $type['label'] ?? strtoupper($type['name']),
                'family' => $type['family'] ?? 'Shared vCPU',
                'cores' => $type['cores'],
                'memory_gb' => $type['memory_gb'],
                'disk_gb' => $type['disk_gb'],
                'cost_pence' => $cost,
                'price_pence' => array_map($this->customerPrice(...), $cost),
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
     * Everything the order form needs: every provider, and the regions and sizes of those that can be
     * ordered. A provider that can't be reached is left out with its error, so the form still renders.
     *
     * @return array{providers: array<string, array{label: string, icon: string, blurb: string, available: bool}>, options: array<string, array{regions: list<array{name: string, city: string, country: string}>, sizes: list<array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, cost_pence: array<string, int>, price_pence: array<string, int>, cost_breakdown: array<string, array{server: int, backups: int}>, price_breakdown: array<string, array{server: int, backups: int, management: int}>}>}>, catalogueError: ?string, defaults: array<string, array{location: mixed, server_type: mixed}>}
     */
    public function orderForm(): array
    {
        $options = [];
        $error = null;
        foreach ($this->providers() as $key => $provider) {
            if (! $provider['available']) {
                continue;
            }
            try {
                $options[$key] = $this->options($key);
            } catch (ServerProviderException $e) {
                $error = $e->getMessage();
            }
        }

        return ['providers' => $this->providers(), 'options' => $options, 'catalogueError' => $error, 'defaults' => [
            'hetzner' => ['location' => config('lifna.hetzner.default_location'), 'server_type' => config('lifna.hetzner.default_server_type')],
            'digitalocean' => ['location' => config('lifna.digitalocean.default_region'), 'server_type' => config('lifna.digitalocean.default_size')],
        ]];
    }

    /**
     * The monthly price a customer pays for a size in a region, or null when it isn't offered there.
     *
     * @throws ServerProviderException
     */
    public function quote(string $provider, string $size, string $region): ?int
    {
        foreach ($this->options($provider)['sizes'] as $option) {
            if ($option['name'] === $size) {
                return $option['price_pence'][$region] ?? null;
            }
        }

        return null;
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
     * What the customer's monthly price is made of. The server and backups carry Lifna's markup; the
     * management line is the fixed fee plus the rounding up to a whole pound, so the lines add up to the total.
     *
     * @return array{server: int, backups: int, management: int}
     */
    public function priceBreakdown(int $serverCostPence, int $backupCostPence): array
    {
        $factor = 1 + config()->integer('lifna.dedicated.markup_percent') / 100;
        $server = (int) round($serverCostPence * $factor);
        $backups = (int) round($backupCostPence * $factor);

        return [
            'server' => $server,
            'backups' => $backups,
            'management' => $this->customerPrice($serverCostPence + $backupCostPence) - $server - $backups,
        ];
    }

    public function customerPrice(int $costPence): int
    {
        $markedUp = (int) round($costPence * (1 + config()->integer('lifna.dedicated.markup_percent') / 100));

        // Round up to a whole pound so prices read cleanly on the order page.
        return (int) (ceil(($markedUp + config()->integer('lifna.dedicated.management_fee_pence')) / 100) * 100);
    }
}
