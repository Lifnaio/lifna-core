<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

/**
 * Turns "what will you run?" into a server size. These are starting points, not limits: every environment can use up to
 * lifna.pod.environment_memory, and Lifna shows how full a server is and can move it up a size later.
 */
class ServerSizeGuide
{
    public const string DEFAULT = 'small';

    /** @return array<string, array{label: string, description: string, cores: int, memory_gb: int}> smallest first */
    public function profiles(): array
    {
        return [
            'small' => ['label' => 'One or two small sites', 'description' => 'Brochure sites, blogs and portfolios.', 'cores' => 2, 'memory_gb' => 4],
            'several' => ['label' => 'Three to six small sites, or one busy one', 'description' => 'A handful of client sites, or a site people sign in to.', 'cores' => 4, 'memory_gb' => 8],
            'shop' => ['label' => 'A shop, or seven to twelve small sites', 'description' => 'Drupal Commerce, big catalogues, or a growing portfolio.', 'cores' => 4, 'memory_gb' => 16],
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
}
