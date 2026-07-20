<?php

namespace App\Services;

use App\Models\Environment;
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

        // Only emit routes for envs the provisioner has actually created — server_path
        // is populated by RealSiteProvisioningService::createEnvironment after the
        // container is up. Seeded/demo envs without a real backend are skipped so
        // they don't show 404s from Traefik routing to a non-existent container.
        Environment::query()
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->whereNotNull('url')
            ->whereNotNull('server_path')
            ->whereHas('site', fn ($query) => $query->whereNotIn('status', ['deleted', 'deleting']))
            ->with('site')
            ->get()
            ->each(function (Environment $env) use (&$routers, &$services): void {
                $host = parse_url($env->url, PHP_URL_HOST);
                if (! $host) {
                    return;
                }
                $service = $this->serviceName($env);
                $routers[$service] = $this->routerDefinition($host, $service, $this->usesHttps($env));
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
        \App\Models\Site::query()
            ->whereNotNull('custom_domain')
            ->where('custom_domain_verified', true)
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->with('productionEnvironment')
            ->get()
            ->each(function ($site) use (&$routers): void {
                $env = $site->productionEnvironment;
                if (! $env || ! $env->server_path) {
                    return;
                }
                $service = $this->serviceName($env);
                $custom = $service . '-site-custom';
                $routers[$custom] = $this->routerDefinition($site->custom_domain, $service, $this->usesHttps($env));
            });

        $config = ['http' => ['routers' => $routers, 'services' => $services]];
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

    /**
     * Local DDEV routes are plain HTTP on :8080; production routes are HTTPS.
     */
    private function routerDefinition(string $host, string $service, bool $secure): array
    {
        $router = [
            'rule' => "Host(`{$host}`)",
            'service' => $service,
            'entryPoints' => [$secure ? 'websecure' : 'web'],
        ];

        if ($secure) {
            $router['tls'] = [
                'certResolver' => 'letsencrypt',
            ];
        }

        return $router;
    }
}
