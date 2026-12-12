<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\Site;
use App\Services\BunnyCdnService;
use App\Services\CdnPurgeService;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

class ApplyCdnCacheDefaultsCommand extends Command
{
    protected $signature = 'lifna:cdn-cache-defaults
        {--site= : Limit to one site slug}
        {--dry-run : Show the pull zone settings that would change without changing anything}';

    protected $description = 'Apply Lifna\'s Bunny pull zone caching defaults and enable Drupal page caching behind the CDN';

    public function handle(BunnyCdnService $bunny, SiteProvisioningService $provisioner, CdnPurgeService $cdnPurge): int
    {
        if (! $bunny->configured()) {
            $this->error('Bunny CDN is not configured for this Lifna install.');

            return self::FAILURE;
        }

        $query = Site::where('bunny_cdn_enabled', true)->whereNotNull('bunny_pull_zone_id');
        if ($slug = $this->option('site')) {
            $query->where('slug', $slug);
        }

        $sites = $query->get();
        if ($sites->isEmpty()) {
            $this->info('No Bunny CDN sites matched.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $failed = 0;

        foreach ($sites as $site) {
            $this->line("{$site->slug} (pull zone {$site->bunny_pull_zone_id})");
            $alreadyOptedIn = $site->bunny_cache_defaults_at !== null;

            try {
                $diff = $dryRun ? $bunny->cachingDefaultsDiff($site) : $bunny->applyCachingDefaults($site);
            } catch (\Throwable $e) {
                $failed++;
                $site->update(['bunny_last_error' => $e->getMessage()]);
                $this->error('  failed: ' . $e->getMessage());

                continue;
            }

            foreach ($diff as $key => $value) {
                $this->line("  {$key}: " . json_encode($value));
            }
            if ($diff === []) {
                $this->line('  pull zone already matches the defaults');
            }

            if ($dryRun) {
                continue;
            }

            // Deploys run this for every site, so new edge rules reach existing pull zones here.
            try {
                $bunny->syncDrupalDynamicPaths($site);
            } catch (\Throwable $e) {
                $failed++;
                $site->update(['bunny_last_error' => $e->getMessage()]);
                $this->error('  edge rule sync failed: ' . $e->getMessage());

                continue;
            }

            // Only refresh Drupal and purge the first time.
            if ($alreadyOptedIn && $diff === []) {
                continue;
            }

            $production = $site->productionEnvironment()->where('status', 'active')->first();
            if (! $production instanceof Environment) {
                $this->warn('  no active production environment; Drupal settings will update on its next start');

                continue;
            }

            // Rewrites lifna.settings.php with the page max-age, then clears Drupal's
            // page cache, which still holds responses stamped no-cache.
            $repair = $provisioner->repairRuntimeConfig($production);
            $rebuild = $repair['success'] ? $provisioner->runDrushCommand($production, 'cache:rebuild') : $repair;
            if (! ($rebuild['success'] ?? false)) {
                $failed++;
                $this->error('  Drupal settings update failed: ' . trim((string) ($rebuild['output'] ?? '')));

                continue;
            }

            $purge = $cdnPurge->purgeSite($site->fresh());
            $this->info('  done. ' . $purge['message']);
        }

        $this->info("Checked {$sites->count()} site(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
