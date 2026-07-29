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

        try {
            $this->bunny->purge($site);

            return ['attempted' => true, 'success' => true, 'message' => 'Bunny CDN cache purged.'];
        } catch (\Throwable $e) {
            $site->update(['bunny_last_error' => $e->getMessage()]);
            Log::warning('Bunny CDN purge failed', [
                'site_id' => $site->id,
                'error' => $e->getMessage(),
            ]);

            return ['attempted' => true, 'success' => false, 'message' => 'Bunny CDN purge failed: ' . $e->getMessage()];
        }
    }
}
