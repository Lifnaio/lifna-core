<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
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
            ->whereNotNull('custom_domain')
            ->where('custom_domain_verified', true)
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->get()
            ->each(function (Site $site) use (&$results): void {
                $ok = $results[$site->custom_domain] ?? $this->ensureHost($site->custom_domain);
                $results[$site->custom_domain] = $ok;
                $site->update(['ssl_status' => $ok ? 'active' : 'failed']);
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

    private function hostsForEnvironment(Environment $env): array
    {
        if (! $env->url || parse_url($env->url, PHP_URL_SCHEME) !== 'https') {
            return [];
        }

        $hosts = array_filter([parse_url($env->url, PHP_URL_HOST)]);

        if (! $env->isProduction() && $env->custom_domain && $env->custom_domain_verified) {
            $hosts[] = $env->custom_domain;
        }

        if ($env->isProduction() && $env->site?->custom_domain && $env->site->custom_domain_verified) {
            $hosts[] = $env->site->custom_domain;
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
