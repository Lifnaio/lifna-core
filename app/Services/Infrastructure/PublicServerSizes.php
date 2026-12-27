<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The server sizes the public pages suggest, at what they cost today in the region servers go to by default.
 * A public page must not wait for the provider, or break without it: prices are kept for a week and refreshed after a
 * response, and with none at all the sizes are still shown, unpriced.
 *
 * @phpstan-import-type Step from ServerSizeGuide
 */
class PublicServerSizes
{
    // Numbered because steps are kept for a week: a new shape needs a new key, or a deploy would read the old one.
    private const string KEY = 'lifna.public_server_sizes.2';

    public function __construct(private readonly ServerCatalogue $catalogue, private readonly ServerSizeGuide $guide) {}

    /** @return list<Step> */
    public function steps(): array
    {
        if (! array_key_exists('hetzner', $this->catalogue->customerProviders()) || ! $this->catalogue->available('hetzner') || Cache::has(self::KEY . '.failed')) {
            return $this->guide->steps([], '');
        }
        try {
            /** @var list<Step> $steps */
            $steps = Cache::flexible(self::KEY, [3600, 604800], function (): array {
                $offer = $this->catalogue->options('hetzner');
                $regions = array_column($offer['regions'], 'name');
                $default = config()->string('lifna.hetzner.default_location');

                $steps = $this->guide->steps($offer['sizes'], in_array($default, $regions, true) ? $default : ($regions[0] ?? ''));

                return $steps !== [] ? $steps : throw new \RuntimeException('No server size on sale is big enough for the guide.');
            });

            return $steps;
        } catch (\Throwable $e) {
            Log::warning('Server prices for the public pages could not be loaded', ['message' => $e->getMessage()]);
            Cache::put(self::KEY . '.failed', true, now()->addMinutes(5));

            return $this->guide->steps([], '');
        }
    }
}
