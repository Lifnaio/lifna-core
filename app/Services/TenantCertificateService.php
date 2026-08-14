<?php

namespace App\Services;

use App\Models\Action;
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
                $previousSslStatus = $env->ssl_status;

                foreach ($this->hostsForEnvironment($env) as $host) {
                    $results[$host] = $this->ensureHost($host);
                }

                $checkedHost = null;
                $primaryHost = parse_url($env->url, PHP_URL_HOST);
                if ($primaryHost && isset($results[$primaryHost])) {
                    $env->ssl_status = $results[$primaryHost] ? 'active' : 'failed';
                    $checkedHost = $primaryHost;
                }

                if ($env->custom_domain && $env->custom_domain_verified) {
                    $env->ssl_status = $results[$env->custom_domain] ? 'active' : 'failed';
                    $checkedHost = $env->custom_domain;
                }

                $env->save();
                $site = $env->site instanceof Site ? $env->site : null;
                $this->recordSslActivity($site, $env, $checkedHost, $previousSslStatus, $env->ssl_status);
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
                        $previousSslStatus = $domain->ssl_status;
                        $domain->update(['ssl_status' => $ok ? 'active' : 'failed']);
                        $domain->refresh();
                        $this->recordSslActivity($site, null, $host, $previousSslStatus, $domain->ssl_status);
                    }
                }

                /** @var SiteDomain|null $primary */
                $primary = $site->domains->firstWhere('is_primary', true);
                if ($primary) {
                    $site->update(['ssl_status' => $primary->ssl_status]);
                } elseif ($site->custom_domain) {
                    $previousSslStatus = $site->ssl_status;
                    $site->update(['ssl_status' => ($results[$site->custom_domain] ?? false) ? 'active' : 'failed']);
                    $site->refresh();
                    $this->recordSslActivity($site, null, $site->custom_domain, $previousSslStatus, $site->ssl_status);
                }
            });

        return $results;
    }

    public function ensureEnvironment(Environment $env): array
    {
        $this->router->regenerate();

        $previousSslStatus = $env->ssl_status;
        $results = [];
        foreach ($this->hostsForEnvironment($env) as $host) {
            $results[$host] = $this->ensureHost($host);
        }

        $primaryHost = parse_url($env->url, PHP_URL_HOST);
        if ($primaryHost && isset($results[$primaryHost])) {
            $env->update(['ssl_status' => $results[$primaryHost] ? 'active' : 'failed']);
            $env->refresh();
            $site = $env->site instanceof Site ? $env->site : null;
            $this->recordSslActivity($site, $env, $primaryHost, $previousSslStatus, $env->ssl_status);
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

    private function recordSslActivity(?Site $site, ?Environment $env, ?string $host, ?string $before, ?string $after): void
    {
        if (! $host || $before === $after || ! in_array($after, ['active', 'failed'], true)) {
            return;
        }

        $message = $after === 'active'
            ? "SSL certificate active for {$host}."
            : "SSL certificate check failed for {$host}.";

        Action::create([
            'site_id' => $site instanceof Site ? $site->id : $env?->site_id,
            'environment_id' => $env?->id,
            'user_id' => null,
            'type' => 'ssl',
            'status' => $after === 'active' ? 'success' : 'failed',
            'progress' => 100,
            'message' => $message,
            'log' => '[' . now()->toTimeString() . '] ' . $message . "\n",
            'metadata' => [
                'host' => $host,
                'previous_ssl_status' => $before,
                'ssl_status' => $after,
            ],
            'started_at' => now(),
            'finished_at' => now(),
            'duration_seconds' => 0,
        ]);
    }
}
