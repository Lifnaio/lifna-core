<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Yaml\Yaml;

/**
 * Generates Traefik dynamic config (file-provider) for all tenant environments.
 * Called after createEnvironment / deleteEnvironment so the routes track DB state.
 *
 * The file lives at docker/traefik/dynamic/lifna-routes.yml and is mounted into
 * the Traefik container at /etc/traefik/dynamic. Traefik watches the dir.
 *
 * Why a file provider instead of the docker provider: Traefik's bundled docker SDK
 * fails API version negotiation against Docker 29 / OrbStack (rejected as "client
 * 1.24 too old"). The file provider is daemon-agnostic — Lifna already knows the
 * routing it wants, so we just emit it directly.
 */
class TraefikRouter
{
    public function __construct(private readonly string $configPath = '') {}

    /**
     * Rebuild the dynamic config from the current set of provisioned environments.
     * Idempotent — write a fresh file each time, atomic via tempfile + rename.
     */
    public function regenerate(): void
    {
        $path = $this->resolvedPath();
        if (! $path) {
            return;
        }

        $routers = [];
        $services = [];
        $middlewares = [];

        // Only emit routes for envs the provisioner has actually created — server_path
        // is populated by RealSiteProvisioningService::createEnvironment after the
        // container is up. Seeded/demo envs without a real backend are skipped so
        // they don't show 404s from Traefik routing to a non-existent container.
        Environment::query()
            ->whereNotIn('status', ['deleted', 'deleting', 'paused', 'pausing'])
            ->whereNotNull('url')
            ->whereNotNull('server_path')
            ->whereHas('site', fn ($query) => $query->whereNotIn('status', ['deleted', 'deleting']))
            ->with('site.domains')
            ->get()
            ->each(function (Environment $env) use (&$routers, &$services, &$middlewares): void {
                $host = parse_url($env->url, PHP_URL_HOST);
                if (! $host) {
                    return;
                }
                $service = $this->serviceName($env);
                $routerMiddlewares = [];
                if ($env->isProduction() && $env->site instanceof Site) {
                    $canonicalHost = $this->canonicalHostFor($env->site);
                    if ($canonicalHost && strcasecmp($host, $canonicalHost) !== 0) {
                        $middleware = $service . '-platform-redirect';
                        $middlewares[$middleware] = $this->redirectDefinition($host, $canonicalHost);
                        $routerMiddlewares[] = $middleware;
                    }
                }

                $routers[$service] = $this->routerDefinition($host, $service, $this->usesHttps($env), $routerMiddlewares);
                $services[$service] = [
                    'loadBalancer' => [
                        'servers' => [
                            ['url' => 'http://' . $service . ':80'],
                        ],
                    ],
                ];

                // Per-branch custom domain (non-prod envs only — prod domain lives on Site).
                if (! $env->isProduction() && $env->custom_domain && $env->custom_domain_verified) {
                    $custom = $service . '-custom';
                    $routers[$custom] = $this->routerDefinition($env->custom_domain, $service, $this->usesHttps($env));
                }
            });

        // Production-level custom domains live on the Site model.
        Site::query()
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->where(function ($query): void {
                $query->whereHas('domains', fn ($domainQuery) => $domainQuery->where('verified', true))
                    ->orWhere(fn ($legacyQuery) => $legacyQuery
                        ->whereNotNull('custom_domain')
                        ->where('custom_domain_verified', true));
            })
            ->with(['productionEnvironment', 'domains'])
            ->get()
            ->each(function (Site $site) use (&$routers, &$middlewares): void {
                $env = $site->productionEnvironment;
                if (! $env instanceof Environment || ! $env->server_path) {
                    return;
                }
                $service = $this->serviceName($env);
                /** @var SiteDomain|null $primary */
                $primary = $site->domains->first(fn (SiteDomain $domain): bool => $domain->is_primary && $domain->verified)
                    ?: $site->domains->firstWhere('verified', true);
                if (! $primary && $site->custom_domain && $site->custom_domain_verified) {
                    $custom = $service . '-site-custom';
                    $routers[$custom] = $this->routerDefinition($site->custom_domain, $service, $this->usesHttps($env));

                    return;
                }

                if (! $primary) {
                    return;
                }

                $primaryRouter = $service . '-site-custom-' . $primary->id;
                $routers[$primaryRouter] = $this->routerDefinition($primary->domain, $service, $this->usesHttps($env));

                $site->domains
                    ->where('verified', true)
                    ->reject(fn ($domain): bool => $domain->id === $primary->id)
                    ->each(function (SiteDomain $domain) use (&$routers, &$middlewares, $service, $env, $primary): void {
                        $middleware = $service . '-redirect-' . $domain->id;
                        $middlewares[$middleware] = $this->redirectDefinition($domain->domain, $primary->domain);

                        $router = $service . '-site-custom-' . $domain->id;
                        $routers[$router] = $this->routerDefinition($domain->domain, $service, $this->usesHttps($env), [$middleware]);
                    });
            });

        $http = ['routers' => $routers, 'services' => $services];
        if ($middlewares !== []) {
            $http['middlewares'] = $middlewares;
        }
        $config = ['http' => $http];
        $yaml = Yaml::dump($config, 6, 2);

        $tmp = $path . '.tmp';
        file_put_contents($tmp, $yaml);
        rename($tmp, $path);

        Log::info('TraefikRouter regenerated', ['routes' => count($routers), 'path' => $path]);
    }

    private function resolvedPath(): ?string
    {
        if ($this->configPath !== '') {
            return $this->configPath;
        }
        $base = base_path('docker/traefik/dynamic');
        if (! is_dir($base)) {
            // No-op in tests / hosts that don't have the dir mounted.
            return null;
        }

        return $base . '/lifna-routes.yml';
    }

    private function serviceName(Environment $env): string
    {
        return 'lifna-' . $env->site->slug . '-' . $env->slug;
    }

    private function usesHttps(Environment $env): bool
    {
        return parse_url($env->url, PHP_URL_SCHEME) === 'https';
    }

    private function canonicalHostFor(Site $site): ?string
    {
        $domains = $site->relationLoaded('domains') ? $site->domains : $site->domains()->get();
        /** @var SiteDomain|null $primary */
        $primary = $domains->first(fn (SiteDomain $domain): bool => $domain->is_primary && $domain->verified)
            ?: $domains->first(fn (SiteDomain $domain): bool => $domain->verified);

        if ($primary instanceof SiteDomain && filled($primary->domain)) {
            return strtolower($primary->domain);
        }

        if ($site->custom_domain && $site->custom_domain_verified) {
            return strtolower($site->custom_domain);
        }

        return null;
    }

    /**
     * Local DDEV routes are plain HTTP on :8080; production routes are HTTPS.
     */
    /**
     * @param  array<int, string>  $middlewares
     * @return array<string, mixed>
     */
    private function routerDefinition(string $host, string $service, bool $secure, array $middlewares = []): array
    {
        $router = [
            'rule' => "Host(`{$host}`)",
            'service' => $service,
            'entryPoints' => [$secure ? 'websecure' : 'web'],
        ];

        if ($middlewares !== []) {
            $router['middlewares'] = $middlewares;
        }

        if ($secure) {
            $router['tls'] = [
                'certResolver' => 'letsencrypt',
            ];
        }

        return $router;
    }

    /** @return array<string, mixed> */
    private function redirectDefinition(string $fromHost, string $toHost): array
    {
        return [
            'redirectRegex' => [
                'regex' => '^https?://' . preg_quote($fromHost, '/') . '/?(.*)',
                'replacement' => 'https://' . $toHost . '/${1}',
                'permanent' => true,
            ],
        ];
    }
}
