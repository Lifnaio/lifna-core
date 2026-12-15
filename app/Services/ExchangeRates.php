<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Daily reference exchange rates (the European Central Bank's, via Frankfurter, which needs no key).
 * Falls back to the rates set in config when the service can't be reached, so prices always render.
 */
class ExchangeRates
{
    private const array FALLBACKS = ['EUR' => 'lifna.dedicated.eur_to_gbp', 'USD' => 'lifna.dedicated.usd_to_gbp'];

    public function toGbp(string $currency): float
    {
        $currency = strtoupper($currency);
        if ($currency === 'GBP') {
            return 1.0;
        }

        $key = "lifna.exchange_rate.{$currency}.GBP";
        $live = Cache::get($key);
        if (! is_float($live)) {
            $live = $this->fetch($currency) ?? 0.0;
            // A failed fetch is cached briefly too, so a down service doesn't slow every page.
            Cache::put($key, $live, $live > 0 ? now()->addHours(12) : now()->addMinutes(30));
        }

        return $live > 0 ? $live : config()->float(self::FALLBACKS[$currency] ?? 'lifna.dedicated.eur_to_gbp');
    }

    private function fetch(string $currency): ?float
    {
        $url = config('lifna.exchange_rates_url');
        if (! is_string($url) || $url === '') {
            return null;
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get(rtrim($url, '/') . '/latest', ['base' => $currency, 'symbols' => 'GBP']);
        } catch (\Throwable $e) {
            Log::warning('Exchange rates unreachable', ['currency' => $currency, 'error' => $e->getMessage()]);

            return null;
        }
        $rate = $response->json('rates.GBP');

        return $response->successful() && is_numeric($rate) ? (float) $rate : null;
    }
}
