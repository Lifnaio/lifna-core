<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

/**
 * Turns "what will you run?" into a server size. These are starting points, not limits: every environment can use up to
 * lifna.pod.environment_memory, and Lifna shows how full a server is and can move it up a size later.
 *
 * The figures are judgement, not measurement. The one real check: six small, quiet sites used 43% of an 8 GB server.
 *
 * @phpstan-type Step array{holds: int, cores: int, memory_gb: float, disk_gb: int|null, cost_pence: int|null}
 * @phpstan-type Suggestion array{servers: int, sites_each: int, step: Step|null}
 */
class ServerSizeGuide
{
    public const string DEFAULT = 'small';

    /** Kinds of site, by how many small ones each takes the room of. They match the profiles: one busy site needs 8 GB and one shop 16 GB, each with room for a staging copy. */
    public const array KINDS = [
        'small' => ['label' => 'Small', 'description' => 'Brochure sites, blogs and portfolios.', 'weight' => 1],
        'busy' => ['label' => 'Busy', 'description' => 'Lots of visitors, or people who sign in.', 'weight' => 5.5],
        'shop' => ['label' => 'Shops', 'description' => 'Drupal Commerce or a big catalogue.', 'weight' => 11],
    ];

    /** A staging copy has a database and files of its own but hardly any visitors, whatever its live site is like. */
    public const float STAGING_WEIGHT = 0.5;

    /** However much memory there is, one server going down shouldn't take more sites than this with it. */
    public const int SITES_PER_SERVER = 12;

    /** @return array<string, array{label: string, description: string, cores: int, memory_gb: int, holds: int}> smallest first; `holds` is how many small sites fit comfortably */
    public function profiles(): array
    {
        return [
            'small' => ['label' => 'One or two small sites', 'description' => 'Brochure sites, blogs and portfolios.', 'cores' => 2, 'memory_gb' => 4, 'holds' => 2],
            'several' => ['label' => 'Three to six small sites, or one busy one', 'description' => 'A handful of client sites, or a site people sign in to.', 'cores' => 4, 'memory_gb' => 8, 'holds' => 6],
            'shop' => ['label' => 'A shop, or seven to twelve small sites', 'description' => 'Drupal Commerce, big catalogues, or a growing portfolio.', 'cores' => 4, 'memory_gb' => 16, 'holds' => 12],
            'large' => ['label' => 'Several busy sites or shops', 'description' => 'Heavy traffic that can’t be cached, or lots of test copies.', 'cores' => 8, 'memory_gb' => 32, 'holds' => 24],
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
                $steps[] = ['holds' => $profile['holds'], 'cores' => $profile['cores'], 'memory_gb' => (float) $profile['memory_gb'], 'disk_gb' => null, 'cost_pence' => null];

                continue;
            }
            $size = $byName[$this->recommend($sizes, $region, $key) ?? ''] ?? null;
            if ($size !== null && $size['memory_gb'] >= $profile['memory_gb'] && $size['cores'] >= $profile['cores']) {
                $steps[] = ['holds' => $profile['holds'], 'cores' => $size['cores'], 'memory_gb' => $size['memory_gb'], 'disk_gb' => $size['disk_gb'], 'cost_pence' => $size['cost_pence'][$region]];
            }
        }

        return $steps;
    }

    /**
     * The fewest servers these sites sit comfortably on, and the size of each. resources/js/lib/pricing.js answers the
     * same way in the browser.
     *
     * @param  list<Step>  $steps
     * @return Suggestion
     */
    public function suggest(array $steps, int $sites, string $kind = 'small', bool $staging = false): array
    {
        $weight = (self::KINDS[$kind] ?? self::KINDS['small'])['weight'] + ($staging ? self::STAGING_WEIGHT : 0);
        $most = $steps === [] ? 0 : max(array_column($steps, 'holds'));
        $each = min(self::SITES_PER_SERVER, max(1, (int) floor($most / $weight)));
        $servers = max(1, (int) ceil($sites / $each));
        $sitesEach = (int) ceil($sites / $servers);
        foreach ($steps as $step) {
            if ($step['holds'] >= $sitesEach * $weight) {
                return ['servers' => $servers, 'sites_each' => $sitesEach, 'step' => $step];
            }
        }

        return ['servers' => $servers, 'sites_each' => $sitesEach, 'step' => null];
    }
}
