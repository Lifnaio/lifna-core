<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Facades\Log;

class CdnPurgeService
{
    public function __construct(private readonly BunnyCdnService $bunny) {}

    /**
     * @return array{attempted: bool, success: bool, message: string}
     */
    public function purgeAfterProductionChange(Environment $env): array
    {
        if (! $env->isProduction()) {
            return ['attempted' => false, 'success' => true, 'message' => 'CDN purge skipped for non-production environment.'];
        }

        $site = $env->site()->first();

        return $this->purgeSite($site instanceof Site ? $site : null);
    }

    /**
     * @return array{attempted: bool, success: bool, message: string}
     */
    public function purgeSite(?Site $site): array
    {
        if (! $site instanceof Site || ! $site->hasBunnyCdn()) {
            return ['attempted' => false, 'success' => true, 'message' => 'CDN purge skipped because Bunny CDN is not enabled.'];
        }

        if (! $this->bunny->configured()) {
            return ['attempted' => false, 'success' => true, 'message' => 'CDN purge skipped because Bunny is not configured.'];
        }

        // A failed edge rule sync must not stop the purge: a cached bad response then stays
        // live until someone purges from Bunny's own dashboard.
        $syncError = null;
        try {
            $this->bunny->syncDrupalDynamicPaths($site);
        } catch (\Throwable $e) {
            $syncError = $e->getMessage();
            Log::warning('Bunny CDN edge rule sync failed before a purge', ['site_id' => $site->id, 'error' => $syncError]);
        }

        try {
            $this->bunny->purge($site);
            $this->bunny->purgeUrls($site, $this->drupalSessionUrls($site));

            if ($syncError !== null) {
                $site->update(['bunny_last_error' => $syncError]);

                return ['attempted' => true, 'success' => false, 'message' => "Bunny CDN cache purged, but the edge rule sync failed: {$syncError}"];
            }

            return ['attempted' => true, 'success' => true, 'message' => 'Bunny CDN cache purged, including Drupal session paths.'];
        } catch (\Throwable $e) {
            $site->update(['bunny_last_error' => $e->getMessage()]);
            Log::warning('Bunny CDN purge failed', [
                'site_id' => $site->id,
                'error' => $e->getMessage(),
            ]);

            return ['attempted' => true, 'success' => false, 'message' => 'Bunny CDN purge failed: ' . $e->getMessage()];
        }
    }

    /**
     * @return array<int, string>
     */
    private function drupalSessionUrls(Site $site): array
    {
        $paths = ['/user', '/user/', '/user/login', '/user/1'];
        $hosts = [];

        $productionUrl = $site->productionEnvironment()->value('url');
        if (is_string($productionUrl) && $productionUrl !== '') {
            $hosts[] = rtrim($productionUrl, '/');
        }

        foreach ([$site->bunny_cdn_hostname, $site->custom_domain] as $host) {
            if (is_string($host) && $host !== '') {
                $hosts[] = str_starts_with($host, 'http') ? rtrim($host, '/') : "https://{$host}";
            }
        }

        foreach ($site->domains()->pluck('domain') as $host) {
            if (is_string($host) && $host !== '') {
                $hosts[] = "https://{$host}";
            }
        }

        $urls = [];
        foreach (array_unique($hosts) as $host) {
            foreach ($paths as $path) {
                $urls[] = $host . $path;
            }
        }

        return array_values(array_unique($urls));
    }
}
