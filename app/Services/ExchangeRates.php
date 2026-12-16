<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ExchangeRate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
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

    /**
     * The ECB rate published for a day (or the last working day before it), stored so an invoice can
     * always be rebuilt with the same rate. Falls back to the config rate, unstored, if none can be had.
     *
     * @return array{rate: float, date: ?CarbonImmutable, source: string}
     */
    public function rateOn(string $currency, CarbonInterface $day): array
    {
        $currency = strtoupper($currency);
        if ($currency === 'GBP') {
            return ['rate' => 1.0, 'date' => null, 'source' => 'none'];
        }

        $exact = ExchangeRate::where('currency', $currency)->whereDate('rate_date', $day->toDateString())->first();
        if ($exact instanceof ExchangeRate) {
            return ['rate' => (float) $exact->rate_to_gbp, 'date' => $exact->rate_date->toImmutable(), 'source' => $exact->source];
        }

        $fetched = $this->fetchOn($currency, $day->toDateString());
        if ($fetched !== null) {
            // Weekends get the last working day's rate, which another lookup may already have stored.
            $stored = ExchangeRate::where('currency', $currency)->whereDate('rate_date', $fetched['date']->toDateString())->first()
                ?? new ExchangeRate(['currency' => $currency, 'rate_date' => $fetched['date']->toDateString()]);
            $stored->fill(['rate_to_gbp' => $fetched['rate'], 'source' => 'ecb'])->save();

            return [...$fetched, 'source' => 'ecb'];
        }

        $recent = ExchangeRate::where('currency', $currency)
            ->whereBetween('rate_date', [$day->copy()->subDays(7)->toDateString(), $day->toDateString()])
            ->orderByDesc('rate_date')
            ->first();
        if ($recent instanceof ExchangeRate) {
            return ['rate' => (float) $recent->rate_to_gbp, 'date' => $recent->rate_date->toImmutable(), 'source' => $recent->source];
        }

        return ['rate' => config()->float(self::FALLBACKS[$currency] ?? 'lifna.dedicated.eur_to_gbp'), 'date' => null, 'source' => 'fallback'];
    }

    private function fetch(string $currency): ?float
    {
        $rate = $this->request($currency, 'latest')?->json('rates.GBP');

        return is_numeric($rate) ? (float) $rate : null;
    }

    /** @return array{rate: float, date: CarbonImmutable}|null */
    private function fetchOn(string $currency, string $date): ?array
    {
        $response = $this->request($currency, $date);
        $rate = $response?->json('rates.GBP');
        if (! is_numeric($rate)) {
            return null;
        }
        // On weekends and holidays the ECB has no rate, and the service answers with the last working day's.
        $published = $response?->json('date');

        return ['rate' => (float) $rate, 'date' => CarbonImmutable::parse(is_string($published) ? $published : $date)];
    }

    private function request(string $currency, string $path): ?Response
    {
        $url = config('lifna.exchange_rates_url');
        if (! is_string($url) || $url === '') {
            return null;
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get(rtrim($url, '/') . '/' . $path, ['base' => $currency, 'symbols' => 'GBP']);
        } catch (\Throwable $e) {
            Log::warning('Exchange rates unreachable', ['currency' => $currency, 'error' => $e->getMessage()]);

            return null;
        }

        return $response->successful() ? $response : null;
    }
}
