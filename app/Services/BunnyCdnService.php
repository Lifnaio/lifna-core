<?php

namespace App\Services;

use App\Models\Action;
use App\Models\Site;
use App\Models\SiteDomain;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class BunnyCdnService
{
    public function configured(): bool
    {
        return (bool) config('lifna.bunny.enabled') && filled(config('lifna.bunny.api_key'));
    }

    public function attachPullZone(Site $site): Site
    {
        $this->assertConfigured();

        if ($site->hasBunnyCdn()) {
            return $site;
        }

        $origin = $this->originUrl($site);
        $originHost = parse_url($origin, PHP_URL_HOST);
        $name = $this->zoneName($site);

        $response = $this->request()->post($this->url('/pullzone'), [
            'Name' => $name,
            'OriginUrl' => $origin,
            'OriginHostHeader' => $originHost,
            'EnableLogging' => true,
            'LoggingIPAnonymizationEnabled' => true,
            'DisableCookies' => true,
            'VerifyOriginSSL' => parse_url($origin, PHP_URL_SCHEME) === 'https',
        ]);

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
            'bunny_last_error' => null,
        ]);

        return $site->fresh();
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

    /**
     * @return array{visits: int, bandwidth_bytes: int}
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
        ];
    }

    public function originUrl(Site $site): string
    {
        $productionUrl = $site->relationLoaded('productionEnvironment')
            ? $site->productionEnvironment?->url
            : $site->productionEnvironment()->value('url');

        if ($productionUrl) {
            return rtrim((string) $productionUrl, '/');
        }

        $domain = config('lifna.domain');
        $scheme = str_ends_with((string) $domain, '.test') ? 'http' : 'https';
        $port = str_ends_with((string) $domain, '.test') ? ':' . config('lifna.local_port') : '';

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

    private function errorMessage(Response $response, string $fallback): string
    {
        $payload = $response->json();
        $message = is_array($payload)
            ? ($payload['Message'] ?? $payload['message'] ?? $payload['Error'] ?? $payload['error'] ?? null)
            : null;

        return $message ?: $fallback;
    }
}
