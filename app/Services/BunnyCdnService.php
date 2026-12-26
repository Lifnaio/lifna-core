<?php

namespace App\Services;

use App\Models\Action;
use App\Models\Site;
use App\Models\SiteDomain;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class BunnyCdnService
{
    public const string FORWARDED_HOST_HEADER = 'X-Lifna-Host';

    public const string FORWARDED_HOST_RULE = 'Lifna forwarded host';

    public function configured(): bool
    {
        return (bool) config('lifna.bunny.enabled') && filled(config('lifna.bunny.api_key'));
    }

    public function attachPullZone(Site $site): Site
    {
        $this->assertConfigured();

        if ($site->hasBunnyCdn()) {
            // An earlier attempt can stop after creating the pull zone, so finish its settings.
            $this->syncDrupalDynamicPaths($site);

            return $site;
        }

        $origin = $this->originUrl($site);
        $originHost = parse_url($origin, PHP_URL_HOST);
        $name = $this->zoneName($site);

        $response = $this->request()->post($this->url('/pullzone'), array_merge([
            'Name' => $name,
            'OriginUrl' => $origin,
            'OriginHostHeader' => $originHost,
            'EnableLogging' => true,
            'LoggingIPAnonymizationEnabled' => true,
            'DisableCookies' => false,
            'VerifyOriginSSL' => parse_url($origin, PHP_URL_SCHEME) === 'https',
        ], $this->cachingDefaults($site)));

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny pull zone creation failed.'));
        }

        $payload = $response->json() ?? [];
        $pullZoneId = $payload['Id'] ?? $payload['id'] ?? null;
        if (! $pullZoneId) {
            throw new RuntimeException('Bunny did not return a pull zone ID.');
        }

        $site->update([
            'bunny_cdn_enabled' => true,
            'bunny_pull_zone_id' => (int) $pullZoneId,
            'bunny_pull_zone_name' => $payload['Name'] ?? $payload['name'] ?? $name,
            'bunny_cdn_hostname' => $this->hostnameFromPayload($payload, $name),
            'bunny_last_synced_at' => now(),
            'bunny_cache_defaults_at' => now(),
            'bunny_last_error' => null,
        ]);

        $site = $site->fresh();
        if ($site instanceof Site) {
            $this->syncDrupalDynamicPaths($site);
        }

        return $site;
    }

    public function purge(Site $site): void
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        $response = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}/purgeCache"), []);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny cache purge failed.'));
        }

        $site->update([
            'bunny_last_synced_at' => now(),
            'bunny_last_error' => null,
        ]);
    }

    /**
     * @param  array<int, string>  $urls
     */
    public function purgeUrls(Site $site, array $urls): void
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        foreach (array_unique($urls) as $url) {
            if (! filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }

            $response = $this->request()->post($this->url('/purge') . '?' . http_build_query([
                'url' => $url,
                'exactPath' => str_ends_with(parse_url($url, PHP_URL_PATH) ?: '', '/'),
            ]), []);

            // Bunny answers 404 for a URL on no pull zone, such as the origin's own hostname: nothing is cached there.
            if ($response->status() === 404) {
                continue;
            }

            if (! $response->successful()) {
                throw new RuntimeException($this->errorMessage($response, "Bunny URL purge failed for {$url}."));
            }
        }
    }

    public function syncDrupalDynamicPaths(Site $site): void
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        $pullZone = $this->pullZone($site);
        $changed = $this->syncCookieForwarding($site, $pullZone);
        $changed = $this->maintainCachingDefaults($site, $pullZone) || $changed;
        $existingRules = $this->edgeRulesFromPayload($pullZone);
        $takenOrder = $this->usedOrderIndexes($existingRules);

        foreach ($this->drupalEdgeRules() as $description => $rule) {
            $existing = $this->findEdgeRule($existingRules, $description);
            $rule['OrderIndex'] = $this->orderIndexFor($rule, $existing, $takenOrder);
            if ($this->edgeRuleMatches($existing, $rule)) {
                continue;
            }

            if (is_array($existing) && is_string($existing['Guid'] ?? null) && $existing['Guid'] !== '') {
                $rule['Guid'] = $existing['Guid'];
            }

            $response = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}/edgerules/addOrUpdate"), $rule);
            if (! $response->successful()) {
                throw new RuntimeException($this->errorMessage($response, "Bunny edge rule setup failed: {$description}."));
            }

            $changed = true;
        }

        if ($changed) {
            $site->update([
                'bunny_last_synced_at' => now(),
                'bunny_last_error' => null,
            ]);
        }
    }

    /**
     * Pull zone settings that let Bunny cache anonymous Drupal pages safely.
     *
     * @return array<string, mixed>
     */
    public function cachingDefaults(Site $site): array
    {
        $defaults = [
            // Smart Cache never caches text/html, which would leave every Drupal page a miss.
            'EnableSmartCache' => false,
            'CacheControlMaxAgeOverride' => -1,
            // Bunny ignores query strings by default, which would serve /search?keys=a for every search.
            'IgnoreQueryStrings' => false,
            'EnableQueryStringOrdering' => true,
            // Logged-in visitors get their own cache key, so they never see a cached anonymous page.
            'CookieVaryParameters' => $this->drupalSessionCookieNames($site),
            'UseStaleWhileUpdating' => true,
            'UseStaleWhileOffline' => true,
            'CacheErrorResponses' => false,
        ];

        $shieldZone = config('lifna.bunny.origin_shield_zone');
        if (is_string($shieldZone) && $shieldZone !== '') {
            $defaults['EnableOriginShield'] = true;
            $defaults['OriginShieldZoneCode'] = $shieldZone;
        }

        return $defaults;
    }

    /**
     * @param  array<string, mixed>|null  $pullZone
     * @return array<string, mixed> settings whose live value differs from the defaults
     */
    public function cachingDefaultsDiff(Site $site, ?array $pullZone = null): array
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        $pullZone ??= $this->pullZone($site);
        $diff = [];

        foreach ($this->cachingDefaults($site) as $key => $desired) {
            $current = $pullZone[$key] ?? $pullZone[lcfirst($key)] ?? null;

            if (is_array($desired)) {
                $currentList = is_array($current) ? array_values(array_filter($current, is_string(...))) : [];
                sort($currentList);
                $desiredList = $desired;
                sort($desiredList);
                if ($currentList !== $desiredList) {
                    $diff[$key] = $desired;
                }

                continue;
            }

            if (is_int($desired) && is_numeric($current) && (int) $current === $desired) {
                continue;
            }

            if ($current !== $desired) {
                $diff[$key] = $desired;
            }
        }

        return $diff;
    }

    /**
     * Applies the caching defaults to an existing pull zone and opts the site in
     * to the Drupal page max-age that relies on them.
     *
     * @return array<string, mixed> the settings that were changed
     */
    public function applyCachingDefaults(Site $site): array
    {
        $diff = $this->cachingDefaultsDiff($site);
        $this->updatePullZone($site, $diff);

        $site->update([
            'bunny_cache_defaults_at' => now(),
            'bunny_last_synced_at' => now(),
            'bunny_last_error' => null,
        ]);

        return $diff;
    }

    /**
     * Drupal names its session cookie after the request host (see
     * SessionConfiguration::getUnprefixedName), so list every host the site answers on.
     *
     * @return array<int, string>
     */
    public function drupalSessionCookieNames(Site $site): array
    {
        $hosts = [];
        $domain = $site->siteDomain();
        $candidates = [
            $site->productionEnvironment()->value('url'),
            $site->bunny_cdn_hostname,
            $site->custom_domain,
            $domain !== '' ? "{$site->slug}.{$domain}" : null,
            ...$site->domains()->pluck('domain')->all(),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            if ($candidate === '') {
                continue;
            }

            $host = parse_url(str_contains($candidate, '://') ? $candidate : "https://{$candidate}", PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[strtolower($host)] = true;
            }
        }

        $names = [];
        foreach (array_keys($hosts) as $host) {
            $hash = substr(hash('sha256', $host), 0, 32);
            $names[] = 'SSESS' . $hash;
            $names[] = 'SESS' . $hash;
        }

        return $names;
    }

    /** @param array<string, mixed> $pullZone */
    private function maintainCachingDefaults(Site $site, array $pullZone): bool
    {
        if (! $site->bunny_cache_defaults_at) {
            return false;
        }

        $diff = $this->cachingDefaultsDiff($site, $pullZone);
        $this->updatePullZone($site, $diff);

        return $diff !== [];
    }

    /** @param array<string, mixed> $settings */
    private function updatePullZone(Site $site, array $settings): void
    {
        if ($settings === []) {
            return;
        }

        $response = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}"), $settings);
        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny cache settings update failed.'));
        }
    }

    public function addCustomHostname(Site $site): void
    {
        if (! $site->custom_domain) {
            return;
        }

        $this->addCustomHostnameFor($site, $site->custom_domain);
    }

    public function addCustomHostnameFor(Site $site, string $hostname): void
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        if (blank($hostname)) {
            return;
        }

        $response = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}/addHostname"), [
            'Hostname' => $hostname,
        ]);

        if (! $response->successful() && ! str_contains(strtolower((string) $response->body()), 'already')) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny custom hostname setup failed.'));
        }

        $site->update([
            'bunny_last_synced_at' => now(),
            'bunny_last_error' => null,
        ]);
    }

    public function activateCustomHostname(Site $site): void
    {
        if (! $site->custom_domain) {
            return;
        }

        $this->activateCustomHostnameFor($site, $site->custom_domain);
    }

    public function activateCustomHostnameFor(Site $site, string $hostname): void
    {
        $this->addCustomHostnameFor($site, $hostname);

        if (blank($hostname)) {
            return;
        }

        $certificate = $this->request()->get($this->url('/pullzone/loadFreeCertificate'), [
            'hostname' => $hostname,
        ]);

        if (! $certificate->successful()) {
            throw new RuntimeException($this->errorMessage($certificate, 'Bunny certificate activation failed.'));
        }

        $forceSsl = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}/setForceSSL"), [
            'Hostname' => $hostname,
            'ForceSSL' => true,
        ]);

        if (! $forceSsl->successful()) {
            throw new RuntimeException($this->errorMessage($forceSsl, 'Bunny HTTPS enforcement failed.'));
        }

        $domain = $site->domains()->where('domain', $hostname)->first();
        $previousSslStatus = $domain instanceof SiteDomain ? $domain->ssl_status : $site->ssl_status;

        $site->update([
            'ssl_status' => 'active',
            'bunny_last_synced_at' => now(),
            'bunny_last_error' => null,
        ]);

        $site->domains()
            ->where('domain', $hostname)
            ->update([
                'ssl_status' => 'active',
                'check_error' => null,
            ]);

        if ($previousSslStatus !== 'active') {
            $message = "SSL certificate active for {$hostname}.";

            Action::create([
                'site_id' => $site->id,
                'environment_id' => null,
                'user_id' => null,
                'type' => 'ssl',
                'status' => 'success',
                'progress' => 100,
                'message' => $message,
                'log' => '[' . now()->toTimeString() . '] ' . $message . "\n",
                'metadata' => [
                    'host' => $hostname,
                    'provider' => 'bunny',
                    'previous_ssl_status' => $previousSslStatus,
                    'ssl_status' => 'active',
                ],
                'started_at' => now(),
                'finished_at' => now(),
                'duration_seconds' => 0,
            ]);
        }
    }

    public function syncCanonicalRedirects(Site $site): void
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        $freshSite = $site->fresh(['domains']);
        if ($freshSite instanceof Site) {
            $site = $freshSite;
        }
        $domains = $site->domains
            ->where('verified', true)
            ->values();
        /** @var SiteDomain|null $primary */
        $primary = $domains->firstWhere('is_primary', true);

        if (! $primary instanceof SiteDomain || blank($primary->domain)) {
            return;
        }

        $canonicalHost = strtolower($primary->domain);
        $desiredRules = [];
        foreach ($domains as $domain) {
            if ($domain->id === $primary->id) {
                continue;
            }

            if (blank($domain->domain)) {
                continue;
            }

            $fromHost = strtolower((string) $domain->domain);
            if ($fromHost === $canonicalHost) {
                continue;
            }

            $description = $this->canonicalRedirectDescription($fromHost, $canonicalHost);
            $desiredRules[$description] = [
                'ActionType' => 1,
                'ActionParameter1' => "https://{$canonicalHost}{{path}}",
                'ActionParameter2' => '301',
                'ActionParameter3' => null,
                'Triggers' => [
                    [
                        'Type' => 0,
                        'PatternMatches' => ["*://{$fromHost}/*"],
                        'PatternMatchingType' => 0,
                        'Parameter1' => null,
                    ],
                ],
                'TriggerMatchingType' => 0,
                'Description' => $description,
                'Enabled' => true,
                'ReadOnly' => false,
            ];
        }

        $pullZone = $this->pullZone($site);
        $changed = $this->syncCookieForwarding($site, $pullZone);
        $changed = $this->maintainCachingDefaults($site, $pullZone) || $changed;
        // A Pod only routes and holds a certificate for the environment's own hostname; the
        // visitor's hostname reaches Drupal through the forwarded-host edge rule instead.
        $originHostHeader = $site->runsOnPods() ? strtolower((string) parse_url($this->originUrl($site), PHP_URL_HOST)) : $canonicalHost;
        $changed = $this->syncOriginHostHeader($site, $pullZone, $originHostHeader) || $changed;

        $existingRules = $this->edgeRulesFromPayload($pullZone);
        foreach ($existingRules as $rule) {
            $description = is_string($rule['Description'] ?? null) ? $rule['Description'] : '';
            if (! str_starts_with($description, 'Lifna canonical redirect: ')) {
                continue;
            }

            if (array_key_exists($description, $desiredRules)) {
                $guid = $rule['Guid'] ?? null;
                if (is_string($guid) && $guid !== '') {
                    $desiredRules[$description]['Guid'] = $guid;
                }
                if (is_int($rule['OrderIndex'] ?? null)) {
                    $desiredRules[$description]['OrderIndex'] = $rule['OrderIndex'];
                }

                continue;
            }

            $guid = $rule['Guid'] ?? null;
            if (is_string($guid) && $guid !== '') {
                $this->deleteEdgeRule($site, $guid);
                $changed = true;
            }
        }

        $takenOrder = $this->usedOrderIndexes(array_filter(
            $existingRules,
            fn (array $rule): bool => ! str_starts_with((string) ($rule['Description'] ?? ''), 'Lifna canonical redirect: ')
                || array_key_exists((string) $rule['Description'], $desiredRules),
        ));
        foreach ($desiredRules as $rule) {
            if (! isset($rule['Guid'])) {
                $rule['OrderIndex'] = $this->orderIndexFor($rule, null, $takenOrder);
            }
            $response = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}/edgerules/addOrUpdate"), $rule);
            if (! $response->successful()) {
                throw new RuntimeException($this->errorMessage($response, 'Bunny canonical redirect setup failed.'));
            }

            $changed = true;
        }

        if ($changed) {
            $this->purge($site);
        }
    }

    /**
     * @return array{visits: int, bandwidth_bytes: int, cache_hit_ratio: float|null}
     */
    public function usage(Site $site, CarbonInterface $from, CarbonInterface $to): array
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        $response = $this->request()->get($this->url('/statistics'), [
            'dateFrom' => $from->toIso8601String(),
            'dateTo' => $to->toIso8601String(),
            'pullZone' => (int) $site->bunny_pull_zone_id,
            'loadErrors' => 'false',
            'hourly' => 'false',
            'loadRequestsServed' => 'true',
            'loadBandwidthUsed' => 'true',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny statistics lookup failed.'));
        }

        $payload = $response->json() ?? [];

        return [
            'visits' => (int) ($payload['TotalRequestsServed'] ?? $payload['totalRequestsServed'] ?? 0),
            'bandwidth_bytes' => (int) ($payload['TotalBandwidthUsed'] ?? $payload['totalBandwidthUsed'] ?? 0),
            'cache_hit_ratio' => $this->ratioFromPayload($payload, 'CacheHitRate', 'cacheHitRate'),
        ];
    }

    /**
     * Bunny's statistics API has no visitor metric, so visitors are counted from
     * the raw access log: one visitor per distinct IP + user agent per UTC day,
     * the same "visit" definition managed WordPress/Drupal hosts bill on. Only
     * successful page requests from non-bot user agents count. Logs are kept
     * for 3 days, so this must run at least daily.
     *
     * @return array{unique_visitors: int, page_views: int}
     */
    public function dailyVisitors(Site $site, CarbonInterface $date): array
    {
        $this->assertConfigured();
        $this->assertPullZone($site);

        $url = rtrim(config()->string('lifna.bunny.logging_url'), '/')
            . '/' . $date->format('m-d-y') . '/' . $site->bunny_pull_zone_id . '.log';

        $response = $this->request()
            ->withHeaders(['Accept-Encoding' => 'gzip'])
            ->timeout(max(60, config()->integer('lifna.bunny.timeout', 15)))
            ->get($url);

        // Bunny answers 404 for a day with no logged requests.
        if ($response->status() === 404) {
            return ['unique_visitors' => 0, 'page_views' => 0];
        }

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny log download failed.'));
        }

        return $this->countVisitorsInLog($response->body());
    }

    /** A pull zone with logging off answers 404 for every day, exactly like a zone nobody visited. */
    public function loggingEnabled(Site $site): bool
    {
        $this->assertConfigured();
        $this->assertPullZone($site);
        $pullZone = $this->pullZone($site);

        return ($pullZone['EnableLogging'] ?? $pullZone['enableLogging'] ?? true) !== false;
    }

    /**
     * @return array{unique_visitors: int, page_views: int}
     */
    public function countVisitorsInLog(string $log): array
    {
        $visitors = [];
        $pageViews = 0;

        foreach (preg_split('/\r\n|\n|\r/', $log) ?: [] as $line) {
            $fields = explode('|', $line);
            if (count($fields) < 10) {
                continue;
            }

            $status = (int) $fields[1];
            $ip = trim($fields[5]);
            $url = trim($fields[7]);
            $userAgent = trim($fields[9]);
            if ($status < 200) {
                continue;
            }
            if ($status >= 400) {
                continue;
            }
            if (! $this->isPageRequest($url)) {
                continue;
            }
            if ($this->isBot($userAgent)) {
                continue;
            }

            $pageViews++;
            $visitors[$ip . '|' . $userAgent] = true;
        }

        return ['unique_visitors' => count($visitors), 'page_views' => $pageViews];
    }

    private function isPageRequest(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        if (str_starts_with($path, '/core/') || str_starts_with($path, '/sites/') || str_starts_with($path, '/modules/') || str_starts_with($path, '/themes/') || str_starts_with($path, '/libraries/')) {
            return false;
        }

        return preg_match('/\.(?:css|js|mjs|map|json|xml|txt|ico|png|jpe?g|gif|svg|webp|avif|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3|wav|ogg|pdf|zip|gz)$/', $path) !== 1;
    }

    private function isBot(string $userAgent): bool
    {
        if ($userAgent === '' || $userAgent === '-') {
            return true;
        }

        return preg_match('/bot|crawl|spider|slurp|scrape|curl|wget|python|httpclient|okhttp|go-http|java\/|libwww|headless|lighthouse|pingdom|uptime|monitor|statuscake|facebookexternalhit|preview|feed|validator/i', $userAgent) === 1;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function ratioFromPayload(array $payload, string $upperKey, string $lowerKey): ?float
    {
        $value = $payload[$upperKey] ?? $payload[$lowerKey] ?? null;

        if (! is_numeric($value)) {
            return null;
        }

        return max(0.0, min(100.0, round((float) $value, 2)));
    }

    public function originUrl(Site $site): string
    {
        $productionUrl = $site->relationLoaded('productionEnvironment')
            ? $site->productionEnvironment?->url
            : $site->productionEnvironment()->value('url');

        if ($productionUrl) {
            return rtrim((string) $productionUrl, '/');
        }

        $domain = $site->siteDomain();
        $scheme = str_ends_with($domain, '.test') ? 'http' : 'https';
        $port = str_ends_with($domain, '.test') ? ':' . config('lifna.local_port') : '';

        return "{$scheme}://{$site->slug}.{$domain}{$port}";
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('Bunny CDN is not configured for this Lifna install.');
        }
    }

    private function assertPullZone(Site $site): void
    {
        if (! $site->hasBunnyCdn()) {
            throw new RuntimeException('This site does not have a Bunny pull zone yet.');
        }
    }

    private function request()
    {
        return Http::withHeaders([
            'AccessKey' => config('lifna.bunny.api_key'),
            'Accept' => 'application/json',
        ])->timeout((int) config('lifna.bunny.timeout', 15));
    }

    private function url(string $path): string
    {
        return rtrim((string) config('lifna.bunny.base_url'), '/') . '/' . ltrim($path, '/');
    }

    private function zoneName(Site $site): string
    {
        $prefix = trim((string) config('lifna.bunny.zone_prefix', 'lifna'), '-');
        $name = strtolower($prefix . '-' . $site->slug . '-' . $site->id);
        $name = preg_replace('/[^a-z0-9-]+/', '-', $name);

        return trim((string) $name, '-');
    }

    private function hostnameFromPayload(array $payload, string $name): string
    {
        foreach ($payload['Hostnames'] ?? $payload['hostnames'] ?? [] as $hostname) {
            $value = $hostname['Value'] ?? $hostname['value'] ?? null;
            if ($value) {
                return $value;
            }
        }

        return $name . '.' . config('lifna.bunny.hostname_suffix', 'b-cdn.net');
    }

    /** @return array<string, mixed> */
    private function pullZone(Site $site): array
    {
        $response = $this->request()->get($this->url("/pullzone/{$site->bunny_pull_zone_id}"));
        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny pull zone lookup failed.'));
        }

        $payload = $response->json() ?? [];
        if (! is_array($payload)) {
            return [];
        }

        $typedPayload = [];
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $typedPayload[$key] = $value;
            }
        }

        return $typedPayload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    private function edgeRulesFromPayload(array $payload): array
    {
        $rules = $payload['EdgeRules'] ?? $payload['edgeRules'] ?? [];

        if (! is_array($rules)) {
            return [];
        }

        $typedRules = [];
        foreach ($rules as $rule) {
            if (is_array($rule)) {
                /** @var array<string, mixed> $rule */
                $typedRules[] = $rule;
            }
        }

        return $typedRules;
    }

    /** @param array<string, mixed> $pullZone */
    private function syncOriginHostHeader(Site $site, array $pullZone, string $canonicalHost): bool
    {
        $current = $pullZone['OriginHostHeader'] ?? $pullZone['originHostHeader'] ?? null;
        $current = is_string($current) ? strtolower($current) : '';

        if ($current === $canonicalHost) {
            return false;
        }

        $response = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}"), [
            'OriginHostHeader' => $canonicalHost,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny origin host header update failed.'));
        }

        $site->update([
            'bunny_last_synced_at' => now(),
            'bunny_last_error' => null,
        ]);

        return true;
    }

    /** @param array<string, mixed> $pullZone */
    private function syncCookieForwarding(Site $site, array $pullZone): bool
    {
        $current = $pullZone['DisableCookies'] ?? $pullZone['disableCookies'] ?? null;
        if ($current === false) {
            return false;
        }

        $response = $this->request()->post($this->url("/pullzone/{$site->bunny_pull_zone_id}"), [
            'DisableCookies' => false,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorMessage($response, 'Bunny cookie forwarding update failed.'));
        }

        return true;
    }

    /**
     * Edge rules Lifna keeps on every Drupal pull zone, keyed by description.
     *
     * None sets an OrderIndex: Bunny stores 0 as "next free" and refuses a new rule whose index is
     * taken, so fixed numbers collide. Without one it appends new rules and leaves existing ones in place.
     *
     * @return array<string, array<string, mixed>>
     */
    public function drupalEdgeRules(): array
    {
        $noCache = [
            'ActionType' => 16,
            'ActionParameter1' => '0',
            'ActionParameter2' => null,
            'ActionParameter3' => null,
        ];

        return [
            // The runner hands this to Drupal as X-Forwarded-Host, so a Pod reached on its own
            // hostname still builds links and redirects for the domain the visitor used.
            self::FORWARDED_HOST_RULE => [
                'ActionType' => 6,
                'ActionParameter1' => self::FORWARDED_HOST_HEADER,
                'ActionParameter2' => '%{Url.Hostname}',
                'ActionParameter3' => null,
                'Triggers' => [
                    ['Type' => 0, 'PatternMatches' => ['*://*/*'], 'PatternMatchingType' => 0, 'Parameter1' => null],
                ],
                'TriggerMatchingType' => 0,
                'Description' => self::FORWARDED_HOST_RULE,
                'Enabled' => true,
                'ReadOnly' => false,
                'ExtraActions' => [],
            ],
            'Lifna Drupal dynamic path cache bypass' => $this->edgeRule(
                'Lifna Drupal dynamic path cache bypass',
                3,
                ['Type' => 0, 'PatternMatches' => ['*://*/user*', '*://*/admin*', '*://*/system/ajax*', '*://*/cart*', '*://*/checkout*'], 'Parameter1' => null],
                [$noCache],
            ),
            // Cookie vary only works for the session cookie names Lifna can predict from
            // the site's hosts; this catches any Drupal session so a logged-in visitor is
            // never served the cached anonymous page (no toolbar on a popular page like /).
            'Lifna Drupal session cache bypass' => $this->edgeRule(
                'Lifna Drupal session cache bypass',
                3,
                ['Type' => 1, 'PatternMatches' => ['*SESS*'], 'Parameter1' => 'Cookie'],
                [$noCache],
            ),
            // Drupal's public max-age is meant for the edge; a browser that kept the
            // anonymous HTML would keep showing it after the visitor logs in.
            'Lifna Drupal HTML browser cache bypass' => $this->edgeRule(
                'Lifna Drupal HTML browser cache bypass',
                16,
                ['Type' => 2, 'PatternMatches' => ['text/html*'], 'Parameter1' => 'Content-Type'],
                [],
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $trigger
     * @param  array<int, array<string, mixed>>  $extraActions
     * @return array<string, mixed>
     */
    private function edgeRule(string $description, int $actionType, array $trigger, array $extraActions): array
    {
        return [
            'ActionType' => $actionType,
            'ActionParameter1' => '0',
            'ActionParameter2' => null,
            'ActionParameter3' => null,
            'Triggers' => [
                [
                    'Type' => $trigger['Type'],
                    'PatternMatches' => $trigger['PatternMatches'],
                    'PatternMatchingType' => 0,
                    'Parameter1' => $trigger['Parameter1'],
                ],
            ],
            'TriggerMatchingType' => 0,
            'Description' => $description,
            'Enabled' => true,
            'ReadOnly' => false,
            'ExtraActions' => $extraActions,
        ];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rules
     * @return array<int, true>
     */
    private function usedOrderIndexes(array $rules): array
    {
        $taken = [];
        foreach ($rules as $rule) {
            if (is_int($rule['OrderIndex'] ?? null)) {
                $taken[$rule['OrderIndex']] = true;
            }
        }

        return $taken;
    }

    /**
     * Bunny refuses two rules with the same OrderIndex, and a pull zone can already hold rules
     * Lifna didn't make (or older Lifna rules) at the index a new rule wants. An existing rule
     * keeps its index; a new one takes the first free index from the one it asks for.
     *
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>|null  $existing
     * @param  array<int, true>  $taken
     */
    private function orderIndexFor(array $rule, ?array $existing, array &$taken): int
    {
        if (is_array($existing) && is_int($existing['OrderIndex'] ?? null)) {
            return $existing['OrderIndex'];
        }

        $index = is_int($rule['OrderIndex'] ?? null) ? $rule['OrderIndex'] : 0;
        while (isset($taken[$index])) {
            $index++;
        }
        $taken[$index] = true;

        return $index;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     * @return array<string, mixed>|null
     */
    private function findEdgeRule(array $rules, string $description): ?array
    {
        foreach ($rules as $rule) {
            if (($rule['Description'] ?? null) === $description) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, mixed>  $desired
     */
    private function edgeRuleMatches(?array $existing, array $desired): bool
    {
        if (! is_array($existing)) {
            return false;
        }

        foreach (['ActionType', 'ActionParameter1', 'TriggerMatchingType', 'Description', 'Enabled'] as $key) {
            if (($existing[$key] ?? null) !== ($desired[$key] ?? null)) {
                return false;
            }
        }

        foreach (['Type', 'PatternMatches', 'Parameter1'] as $key) {
            // Bunny may echo an unset parameter back as an empty string.
            if (($this->firstNestedValue($existing, 'Triggers', $key) ?: null) !== ($this->firstNestedValue($desired, 'Triggers', $key) ?: null)) {
                return false;
            }
        }

        foreach (['ActionType', 'ActionParameter1'] as $key) {
            if ($this->firstNestedValue($existing, 'ExtraActions', $key) !== $this->firstNestedValue($desired, 'ExtraActions', $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function firstNestedValue(array $values, string $listKey, string $valueKey): mixed
    {
        $items = $values[$listKey] ?? null;
        if (! is_array($items)) {
            return null;
        }

        $first = $items[0] ?? null;
        if (! is_array($first)) {
            return null;
        }

        return $first[$valueKey] ?? null;
    }

    private function deleteEdgeRule(Site $site, string $guid): void
    {
        try {
            $response = $this->request()->delete($this->url("/pullzone/{$site->bunny_pull_zone_id}/edgerules/{$guid}"));
            if (! $response->successful() && $response->status() !== 404) {
                throw new RuntimeException($this->errorMessage($response, 'Bunny stale redirect removal failed.'));
            }
        } catch (Throwable $e) {
            $site->update(['bunny_last_error' => $e->getMessage()]);
        }
    }

    private function canonicalRedirectDescription(string $fromHost, string $toHost): string
    {
        return "Lifna canonical redirect: {$fromHost} -> {$toHost}";
    }

    private function errorMessage(Response $response, string $fallback): string
    {
        $payload = $response->json();
        $message = is_array($payload)
            ? ($payload['Message'] ?? $payload['message'] ?? $payload['Error'] ?? $payload['error'] ?? null)
            : null;

        return $message ?: $fallback;
    }
}
