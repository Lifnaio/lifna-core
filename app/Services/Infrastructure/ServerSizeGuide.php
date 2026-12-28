<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

/**
 * Turns "what will you run?" into a server size. These are starting points, not limits: every environment can use up to
 * lifna.pod.environment_memory, and Lifna shows how full a server is and can move it up a size later.
 *
 * Measured in December 2026 on Drupal 11 with its demo content, in containers set up as a Pod runs them: a site and its
 * database settle at about 500 MB with ten visitors loading pages at once, a page from the cache takes 5 ms of
 * processor and one built afresh 85 ms. Six small live sites used 43% of an 8 GB server, which agrees. Marked
 * "estimate" below is what could not be measured: shops, sites with many modules, and how visits bunch together.
 *
 * @phpstan-type Need array{memory_mb: int, cores: float, disk_gb: float}
 * @phpstan-type Room array{memory_mb: int, cores: float, disk_gb: float|null}
 * @phpstan-type Step array{cores: int, memory_gb: float, disk_gb: int|null, cost_pence: int|null, room: Room}
 * @phpstan-type Suggestion array{servers: int, sites_each: int, step: Step|null}
 */
class ServerSizeGuide
{
    public const string DEFAULT = 'small';

    /**
     * What one live site of each kind takes. `memory_mb` covers the site and its database, `pages` is pages in a visit and
     * `page_ms` the processor time an average page takes, after the cache. Only the small site's memory is measured; the
     * times allow twice what bare Drupal needs, and the rest is an estimate.
     */
    public const array KINDS = [
        'small' => ['label' => 'Content', 'description' => 'Brochure sites, blogs and portfolios. Most pages come from the cache.', 'memory_mb' => 550, 'pages' => 3, 'page_ms' => 45],
        'busy' => ['label' => 'Sign-in', 'description' => 'Members, courses or an intranet. Pages are built for each person.', 'memory_mb' => 900, 'pages' => 5, 'page_ms' => 160],
        'shop' => ['label' => 'Shop', 'description' => 'Drupal Commerce or a big catalogue, with baskets and checkouts.', 'memory_mb' => 1500, 'pages' => 6, 'page_ms' => 200],
    ];

    /** Visits to each website in a month, as someone picks them. */
    public const array VISITS = [10_000, 50_000, 100_000, 250_000, 500_000, 1_000_000];

    /** Files each website keeps, in GB, as someone picks them. */
    public const array FILES_GB = [2, 10, 25, 50];

    /**
     * What each service adds for a site, in MB. Meilisearch settled at 570 MB with 25,000 pages
     * or more; indexing briefly takes up to its 1 GB limit, which the room kept for deploys covers. Valkey measured 5 MB empty and 100 MB with 5,000 cached pages; RabbitMQ 105 MB idle, a worker 60 MB idle. One Valkey
     * serves all of a site's environments on a server, and the others run once for each.
     */
    public const array SERVICES = [
        'valkey' => ['label' => 'Valkey', 'description' => 'Faster cache', 'memory_mb' => 128, 'per_copy' => false],
        'meilisearch' => ['label' => 'Meilisearch', 'description' => 'Site search', 'memory_mb' => 576, 'per_copy' => true],
        'rabbitmq' => ['label' => 'RabbitMQ', 'description' => 'Message queue', 'memory_mb' => 256, 'per_copy' => true],
        'worker' => ['label' => 'Queue worker', 'description' => 'Background jobs', 'memory_mb' => 128, 'per_copy' => true],
    ];

    /** A staging copy has hardly any visitors. Beside its live site it shares the database container; elsewhere it brings one. */
    public const int COPY_MEMORY_MB = 200;

    public const int COPY_APART_MEMORY_MB = 350;

    /** However much room there is, one server going down shouldn't take more sites than this with it. */
    public const int SITES_PER_SERVER = 12;

    /** The busiest moments against an average one, for people and bots arriving together. An estimate. */
    public const int PEAK = 10;

    /** Code, releases and database for each environment, on top of its files. */
    public const int SITE_DISK_GB = 2;

    /** Ubuntu, Docker, the Pod agent and the router, as EnvironmentMemoryService allows. */
    public const int SYSTEM_MEMORY_MB = 1024;

    /** The system and the images sites run from. */
    public const int SYSTEM_DISK_GB = 10;

    /** Kept free for a deploy, cron and Composer. */
    private const int DEPLOY_MEMORY_MB = 1024;

    // Capacity is what the kernel leaves of the size on sale, e.g. 7.6 GB of 8.
    private const float USABLE_MEMORY = 0.94;

    /** Shared processors slow down and full disks stop sites, so a server is only planned to be this full. */
    private const array FULL = ['memory' => 0.8, 'cores' => 0.5, 'disk' => 0.8];

    /** What a visit sends: a median home page is 2.9 MB (HTTP Archive, 2025) and the pages after it reuse much of that. */
    public const int VISIT_MB = 4;

    /** What Hetzner includes with each server in the EU, where servers go by default. */
    public const int INCLUDED_TRAFFIC_GB = 20_000;

    /** @return array<string, array{label: string, description: string, cores: int, memory_gb: int}> smallest first */
    public function profiles(): array
    {
        return [
            'small' => ['label' => 'One or two small sites', 'description' => 'Brochure sites, blogs and portfolios.', 'cores' => 2, 'memory_gb' => 4],
            'several' => ['label' => 'Three to eight small sites, or a shop', 'description' => 'A handful of client sites, a site people sign in to, or Drupal Commerce.', 'cores' => 4, 'memory_gb' => 8],
            'shop' => ['label' => 'Nine to twelve small sites, or several shops', 'description' => 'A growing portfolio, big catalogues, or search on every site.', 'cores' => 4, 'memory_gb' => 16],
            'large' => ['label' => 'Several busy sites or shops', 'description' => 'Heavy traffic that can’t be cached, or lots of test copies.', 'cores' => 8, 'memory_gb' => 32],
        ];
    }

    /**
     * The cheapest size sold in the region that is big enough. When none is, the one with the most memory, so there is
     * always something to order.
     *
     * @param  list<array{name: string, cores: int, memory_gb: float, price_pence: array<string, int>}>  $sizes
     */
    public function recommend(array $sizes, string $region, string $profile): ?string
    {
        $needs = $this->profiles()[$profile] ?? $this->profiles()[self::DEFAULT];
        $sold = array_filter($sizes, fn (array $size): bool => isset($size['price_pence'][$region]));
        $enough = array_filter($sold, fn (array $size): bool => $size['memory_gb'] >= $needs['memory_gb'] && $size['cores'] >= $needs['cores']);
        if ($enough === []) {
            usort($sold, fn (array $a, array $b): int => [$b['memory_gb'], $b['cores'], $a['price_pence'][$region]] <=> [$a['memory_gb'], $a['cores'], $b['price_pence'][$region]]);

            return $sold[0]['name'] ?? null;
        }
        usort($enough, fn (array $a, array $b): int => [$a['price_pence'][$region], $b['memory_gb'], $b['cores']] <=> [$b['price_pence'][$region], $a['memory_gb'], $a['cores']]);

        return $enough[0]['name'];
    }

    /**
     * Every recommendation a provider's order form needs, by region and then by profile.
     *
     * @param  array{regions: list<array{name: string, city: string, country: string}>, sizes: list<array{name: string, cores: int, memory_gb: float, price_pence: array<string, int>}>}  $offer
     * @return array<string, array<string, string|null>>
     */
    public function recommendations(array $offer): array
    {
        $byRegion = [];
        foreach ($offer['regions'] as $region) {
            foreach (array_keys($this->profiles()) as $profile) {
                $byRegion[$region['name']][$profile] = $this->recommend($offer['sizes'], $region['name'], $profile);
            }
        }

        return $byRegion;
    }

    /**
     * Each profile's size as sold in a region, smallest first, without the ones it has nothing big enough for. With
     * nothing on sale, the sizes the guide asks for, unpriced.
     *
     * @param  list<array{name: string, cores: int, memory_gb: float, disk_gb: int, cost_pence: array<string, int>, price_pence: array<string, int>}>  $sizes
     * @return list<Step>
     */
    public function steps(array $sizes, string $region): array
    {
        $byName = array_column($sizes, null, 'name');
        $steps = [];
        foreach ($this->profiles() as $key => $profile) {
            if ($sizes === []) {
                $steps[] = $this->step($profile['cores'], (float) $profile['memory_gb'], null, null);

                continue;
            }
            $size = $byName[$this->recommend($sizes, $region, $key) ?? ''] ?? null;
            if ($size !== null && $size['memory_gb'] >= $profile['memory_gb'] && $size['cores'] >= $profile['cores']) {
                $steps[] = $this->step($size['cores'], $size['memory_gb'], $size['disk_gb'], $size['cost_pence'][$region]);
            }
        }

        return $steps;
    }

    /** @return Step */
    private function step(int $cores, float $memoryGb, ?int $diskGb, ?int $costPence): array
    {
        return ['cores' => $cores, 'memory_gb' => $memoryGb, 'disk_gb' => $diskGb, 'cost_pence' => $costPence, 'room' => [
            'memory_mb' => (int) floor(($memoryGb * 1024 * self::USABLE_MEMORY - self::SYSTEM_MEMORY_MB - self::DEPLOY_MEMORY_MB) * self::FULL['memory']),
            'cores' => $cores * self::FULL['cores'],
            'disk_gb' => $diskGb === null ? null : $diskGb * self::FULL['disk'] - self::SYSTEM_DISK_GB,
        ]];
    }

    /**
     * What one live site needs, with a staging copy beside it when `staging`.
     *
     * @param  list<string>  $services
     * @return Need
     */
    public function need(string $kind, int $visits = self::VISITS[0], int $filesGb = self::FILES_GB[0], array $services = [], bool $staging = false): array
    {
        $site = self::KINDS[$kind] ?? self::KINDS[self::DEFAULT];
        $memory = $site['memory_mb'] + ($staging ? self::COPY_MEMORY_MB : 0);
        foreach (array_intersect_key(self::SERVICES, array_flip($services)) as $service) {
            $memory += $service['memory_mb'] * ($staging && $service['per_copy'] ? 2 : 1);
        }

        return [
            'memory_mb' => $memory,
            'cores' => $visits * $site['pages'] / (30 * 86400) * self::PEAK * $site['page_ms'] / 1000,
            'disk_gb' => (float) (self::SITE_DISK_GB + $filesGb) * ($staging ? 2 : 1),
        ];
    }

    /**
     * The fewest servers these sites sit comfortably on, and the size of each. resources/js/lib/pricing.js answers the
     * same way in the browser.
     *
     * @param  list<Step>  $steps
     * @param  Need  $need
     * @return Suggestion
     */
    public function suggest(array $steps, int $sites, array $need): array
    {
        $most = max([1, ...array_map(fn (array $step): int => $this->fits($step['room'], $need), $steps)]);
        $servers = max(1, (int) ceil($sites / min(self::SITES_PER_SERVER, $most)));
        $sitesEach = (int) ceil($sites / $servers);
        foreach ($steps as $step) {
            if ($this->fits($step['room'], $need) >= $sitesEach) {
                return ['servers' => $servers, 'sites_each' => $sitesEach, 'step' => $step];
            }
        }

        return ['servers' => $servers, 'sites_each' => $sitesEach, 'step' => null];
    }

    /**
     * @param  Room  $room
     * @param  Need  $need
     */
    private function fits(array $room, array $need): int
    {
        return (int) floor(min(
            $room['memory_mb'] / $need['memory_mb'],
            $room['cores'] / $need['cores'],
            $room['disk_gb'] === null ? INF : $room['disk_gb'] / $need['disk_gb'],
            self::SITES_PER_SERVER * 100,
        ));
    }

    /**
     * What the browser needs to answer the same way.
     *
     * @param  list<Step>  $steps
     * @return array<string, mixed>
     */
    public function forBrowser(array $steps): array
    {
        return [
            'steps' => $steps,
            'kinds' => self::KINDS,
            'services' => self::SERVICES,
            'copy' => ['memory_mb' => self::COPY_MEMORY_MB, 'apart_memory_mb' => self::COPY_APART_MEMORY_MB],
            'sites_per_server' => self::SITES_PER_SERVER,
            'peak' => self::PEAK,
            'site_disk_gb' => self::SITE_DISK_GB,
            'system' => ['memory_mb' => self::SYSTEM_MEMORY_MB, 'disk_gb' => self::SYSTEM_DISK_GB],
            'usable_memory' => self::USABLE_MEMORY,
            'visit_mb' => self::VISIT_MB,
            'included_traffic_gb' => self::INCLUDED_TRAFFIC_GB,
        ];
    }
}
