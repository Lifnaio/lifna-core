<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EndOfLifeService
{
    public const string CACHE_KEY = 'lifna:end-of-life-catalog';

    /** Lifna product key => endoflife.date product slug */
    private const array PRODUCTS = ['php' => 'php', 'drupal' => 'drupal', 'mariadb' => 'mariadb', 'mysql' => 'mysql', 'node' => 'nodejs'];

    private const array LABELS = ['php' => 'PHP', 'drupal' => 'Drupal core', 'mariadb' => 'MariaDB', 'mysql' => 'MySQL', 'node' => 'Node.js'];

    /** @return array<string, array<string, array{eol: string|null}>> product => cycle => dates */
    public function catalog(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        return is_array($cached) && $cached !== [] ? $this->normalise($cached) : $this->bundled();
    }

    /** Pulls fresh dates from endoflife.date; a product it cannot fetch keeps its last known dates. */
    public function refresh(): int
    {
        $catalog = $this->catalog();
        $refreshed = 0;
        foreach (self::PRODUCTS as $product => $slug) {
            try {
                $response = Http::timeout(15)->acceptJson()->get(rtrim(config()->string('lifna.dependency_checks.eol_api_url'), '/') . '/products/' . $slug);
                $releases = $response->successful() ? $response->json('result.releases') : null;
                if (! is_array($releases)) {
                    continue;
                }
                if ($releases === []) {
                    continue;
                }
                $cycles = [];
                foreach ($releases as $release) {
                    if (is_array($release) && is_string($release['name'] ?? null)) {
                        $eol = $release['eolFrom'] ?? null;
                        $cycles[$release['name']] = ['eol' => is_string($eol) ? $eol : null];
                    }
                }
                $catalog[$product] = $cycles;
                $refreshed++;
            } catch (\Throwable $exception) {
                Log::warning('Could not refresh end-of-life dates', ['product' => $slug, 'error' => $exception->getMessage()]);
            }
        }
        Cache::forever(self::CACHE_KEY, $catalog);

        return $refreshed;
    }

    /**
     * @return array{key: string, label: string, product: string|null, version: string|null, cycle: string|null, eol: CarbonImmutable|null, state: string, detected: bool}
     */
    public function status(string $key, ?string $product, ?string $version, bool $detected = true): array
    {
        $row = [
            'key' => $key,
            'label' => $product !== null ? self::LABELS[$product] ?? $product : (self::LABELS[$key] ?? ucfirst($key)),
            'product' => $product,
            'version' => $version,
            'cycle' => null,
            'eol' => null,
            'state' => 'unknown',
            'detected' => $detected,
        ];
        if ($product === null || $version === null || $version === '') {
            return $row;
        }

        $cycles = $this->catalog()[$product] ?? [];
        $cycle = $this->cycleFor($product, $version, array_keys($cycles));
        if ($cycle === null) {
            return $row;
        }
        $row['cycle'] = $cycle;
        $eol = $cycles[$cycle]['eol'] ?? null;
        if ($eol === null) {
            $row['state'] = 'supported';

            return $row;
        }

        $row['eol'] = CarbonImmutable::parse($eol)->startOfDay();
        $row['state'] = match (true) {
            $row['eol']->lte(now()) => 'end_of_life',
            $row['eol']->lte(now()->addDays(config()->integer('lifna.dependency_checks.eol_warning_days', 180))) => 'ending_soon',
            default => 'supported',
        };

        return $row;
    }

    /**
     * Uses the versions the last audit read from the container, falling back to what Lifna
     * configured for the environment until an audit has run.
     *
     * @return list<array{key: string, label: string, product: string|null, version: string|null, cycle: string|null, eol: CarbonImmutable|null, state: string, detected: bool}>
     */
    public function forEnvironment(Environment $environment): array
    {
        $detected = $environment->getAttribute('runtime_versions');
        $detected = is_array($detected) ? $detected : [];
        $site = $environment->site;
        $site = $site instanceof Site ? $site : null;
        $string = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        $php = $string($detected['php'] ?? null);
        $drupal = $string($detected['drupal'] ?? null);
        $node = $string($detected['node'] ?? null);
        [$dbProduct, $dbVersion] = $this->parseDatabase($string($detected['database'] ?? null));
        $dbDetected = $dbVersion !== null;
        if (! $dbDetected && $site?->usesMariadb()) {
            $tag = explode(':', config()->string('lifna.mariadb.image', 'mariadb:11'), 2)[1] ?? null;
            [$dbProduct, $dbVersion] = ['mariadb', $tag !== null && preg_match('/^\d+(\.\d+)*$/', $tag) ? $tag : null];
        }

        return [
            $this->status('php', 'php', $php ?? $string($environment->php_version ?: $site?->php_version), $php !== null),
            $this->status('drupal', 'drupal', $drupal ?? $string($site?->drupal_version), $drupal !== null),
            $this->status('database', $dbProduct, $dbVersion, $dbDetected),
            $this->status('node', 'node', $node, $node !== null),
        ];
    }

    /**
     * Set when production runs a Drupal major with no supported release left, so only a major upgrade
     * brings security fixes back. An old minor of a supported major (11.3, say) is not reported here.
     *
     * @return array{major: int, version: string, ended: CarbonImmutable, target: int|null}|null
     */
    public function endedDrupalMajor(Site $site): ?array
    {
        $production = $site->relationLoaded('environments') ? $site->environments->firstWhere('type', 'production') : $site->productionEnvironment;
        if (! $production instanceof Environment) {
            return null;
        }
        $detected = $production->getAttribute('runtime_versions');
        $version = is_array($detected) && filled($detected['drupal'] ?? null) ? $detected['drupal'] : $site->drupal_version;
        if (! is_string($version) || preg_match('/^(\d+)(?:\.|$)/', $version, $matches) !== 1) {
            return null;
        }

        $major = (int) $matches[1];
        $ended = null;
        $supported = [];
        foreach ($this->catalog()['drupal'] ?? [] as $cycle => $dates) {
            $cycleMajor = (int) strtok((string) $cycle, '.');
            $eol = $dates['eol'] === null ? null : CarbonImmutable::parse($dates['eol'])->startOfDay();
            if ($eol === null || $eol->gt(now())) {
                $supported[] = $cycleMajor;
            } elseif ($cycleMajor === $major && ($ended === null || $eol->gt($ended))) {
                $ended = $eol;
            }
        }
        if ($ended === null || in_array($major, $supported, true)) {
            return null;
        }
        $newer = array_filter($supported, fn (int $candidate): bool => $candidate > $major);

        return ['major' => $major, 'version' => $version, 'ended' => $ended, 'target' => $newer === [] ? null : min($newer)];
    }

    /** @return array{0: string|null, 1: string|null} */
    public function parseDatabase(?string $version): array
    {
        if ($version === null || ! preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $version, $matches)) {
            return [null, null];
        }

        return [stripos($version, 'mariadb') !== false ? 'mariadb' : 'mysql', $matches[1]];
    }

    /** @param list<int|string> $cycles */
    private function cycleFor(string $product, string $version, array $cycles): ?string
    {
        $parts = explode('.', $version);
        $exact = $product === 'node' ? $parts[0] : $parts[0] . (isset($parts[1]) ? '.' . $parts[1] : '');
        $cycles = array_map(strval(...), $cycles);
        if (in_array($exact, $cycles, true)) {
            return $exact;
        }
        if (isset($parts[1])) {
            return null;
        }

        // A bare major (Drupal "11", image tag "mariadb:11") means its newest release line.
        $sameMajor = array_filter($cycles, fn (string $cycle): bool => explode('.', $cycle)[0] === $parts[0]);
        usort($sameMajor, fn (string $a, string $b): int => version_compare($b, $a));

        return $sameMajor[0] ?? null;
    }

    /** @return array<string, array<string, array{eol: string|null}>> */
    private function bundled(): array
    {
        $data = json_decode((string) file_get_contents(resource_path('data/end-of-life.json')), true);

        return is_array($data) ? $this->normalise($data) : [];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, array<string, array{eol: string|null}>>
     */
    private function normalise(array $data): array
    {
        $catalog = [];
        foreach ($data as $product => $cycles) {
            foreach (is_array($cycles) ? $cycles : [] as $cycle => $dates) {
                $eol = is_array($dates) ? $dates['eol'] ?? null : null;
                $catalog[(string) $product][(string) $cycle] = ['eol' => is_string($eol) ? $eol : null];
            }
        }

        return $catalog;
    }
}
