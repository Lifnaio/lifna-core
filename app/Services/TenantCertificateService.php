<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TenantCertificateService
{
    public function __construct(private readonly TraefikRouter $router) {}

    public function ensureAll(): array
    {
        $this->router->regenerate();

        $results = [];

        Environment::query()
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->whereNotNull('url')
            ->whereNotNull('server_path')
            ->whereHas('site', fn ($query) => $query->whereNotIn('status', ['deleted', 'deleting']))
            ->with('site')
            ->get()
            ->each(function (Environment $env) use (&$results): void {
                foreach ($this->hostsForEnvironment($env) as $host) {
                    $results[$host] = $this->ensureHost($host);
                }

                $primaryHost = parse_url($env->url, PHP_URL_HOST);
                if ($primaryHost && isset($results[$primaryHost])) {
                    $env->ssl_status = $results[$primaryHost] ? 'active' : 'failed';
                }

                if ($env->custom_domain && $env->custom_domain_verified) {
                    $env->ssl_status = $results[$env->custom_domain] ? 'active' : 'failed';
                }

                $env->save();
            });

        Site::query()
            ->where(function ($query): void {
                $query->whereHas('domains', fn ($domainQuery) => $domainQuery->where('verified', true))
                    ->orWhere(fn ($legacyQuery) => $legacyQuery
                        ->whereNotNull('custom_domain')
                        ->where('custom_domain_verified', true));
            })
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->with('domains')
            ->get()
            ->each(function (Site $site) use (&$results): void {
                foreach ($this->hostsForSite($site) as $host) {
                    $ok = $results[$host] ?? $this->ensureHost($host);
                    $results[$host] = $ok;

                    $domain = $site->domains->firstWhere('domain', $host);
                    if ($domain instanceof SiteDomain) {
                        $domain->update(['ssl_status' => $ok ? 'active' : 'failed']);
                    }
                }

                /** @var SiteDomain|null $primary */
                $primary = $site->domains->firstWhere('is_primary', true);
                if ($primary) {
                    $site->update(['ssl_status' => $primary->ssl_status]);
                } elseif ($site->custom_domain) {
                    $site->update(['ssl_status' => ($results[$site->custom_domain] ?? false) ? 'active' : 'failed']);
                }
            });

        return $results;
    }

    public function ensureEnvironment(Environment $env): array
    {
        $this->router->regenerate();

        $results = [];
        foreach ($this->hostsForEnvironment($env) as $host) {
            $results[$host] = $this->ensureHost($host);
        }

        $primaryHost = parse_url($env->url, PHP_URL_HOST);
        if ($primaryHost && isset($results[$primaryHost])) {
            $env->update(['ssl_status' => $results[$primaryHost] ? 'active' : 'failed']);
        }

        return $results;
    }

    /** @return array<int, string> */
    private function hostsForEnvironment(Environment $env): array
    {
        if (! $env->url || parse_url($env->url, PHP_URL_SCHEME) !== 'https') {
            return [];
        }

        $primaryHost = parse_url($env->url, PHP_URL_HOST);
        $hosts = is_string($primaryHost) ? [$primaryHost] : [];

        if (! $env->isProduction() && $env->custom_domain && $env->custom_domain_verified) {
            $hosts[] = $env->custom_domain;
        }

        if ($env->isProduction() && $env->site?->custom_domain && $env->site->custom_domain_verified) {
            $hosts[] = $env->site->custom_domain;
        }

        if ($env->isProduction() && $env->site instanceof Site) {
            $hosts = array_merge($hosts, $this->hostsForSite($env->site));
        }

        return array_values(array_unique($hosts));
    }

    /** @return array<int, string> */
    private function hostsForSite(Site $site): array
    {
        $domains = $site->relationLoaded('domains') ? $site->domains : $site->domains()->get();
        $hosts = $domains
            ->where('verified', true)
            ->pluck('domain')
            ->filter(fn (mixed $domain): bool => is_string($domain))
            ->values()
            ->all();

        if ($hosts === [] && $site->custom_domain && $site->custom_domain_verified) {
            $hosts[] = $site->custom_domain;
        }

        return array_values(array_unique($hosts));
    }

    private function ensureHost(string $host): bool
    {
        try {
            Http::withoutVerifying()->timeout(20)->get("https://{$host}/");

            $response = Http::timeout(20)->get("https://{$host}/");

            return $response->status() < 500;
        } catch (\Throwable $e) {
            Log::warning('Tenant certificate check failed', [
                'host' => $host,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
