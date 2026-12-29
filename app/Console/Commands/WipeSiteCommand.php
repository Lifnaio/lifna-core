<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\SiteProviderCleaner;
use App\Services\SiteProvisioningService;
use App\Services\SiteStorageCleaner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hard-deletes a site, all its environments, backups, deployments, and supporting
 * records — bypasses the GDPR retention scheduling. For local development only.
 */
class WipeSiteCommand extends Command
{
    protected $signature = 'lifna:wipe-site {slug : The slug of the site to wipe}';

    protected $description = 'Force-delete a site and all related records (dev/testing only)';

    public function handle(SiteProvisioningService $provisioner, SiteStorageCleaner $storage, SiteProviderCleaner $providers): int
    {
        $slug = $this->argument('slug');

        $site = Site::withTrashed()->where('slug', $slug)->first();
        if (! $site) {
            $this->error("No site with slug \"{$slug}\".");

            return self::FAILURE;
        }

        $this->warn("Wiping site \"{$site->name}\" ({$slug})...");

        // Tear down real provisioned containers first
        try {
            $provisioner->deleteSite($site);
        } catch (\Throwable $e) {
            $this->warn("  Provisioner cleanup failed: {$e->getMessage()} (continuing)");
        }

        $log = '';
        if ($providers->cleanSite($site, $log) !== null) {
            $this->error('  Its Bunny or Resend settings could not be removed, so the site was kept: ' . trim($log));

            return self::FAILURE;
        }

        try {
            $storage->cleanSite($site);
        } catch (\Throwable $e) {
            $this->error("  Stored files could not be removed, so the site was kept: {$e->getMessage()}");

            return self::FAILURE;
        }

        $site->environments()->withTrashed()->forceDelete();
        $site->deployments()->forceDelete();
        $site->backups()->forceDelete();
        $site->pilotTasks()->delete();
        $site->usageRecords()->forceDelete();
        $site->deletionRequests()->forceDelete();
        DB::table('build_commands')->where('site_id', $site->id)->delete();
        $site->forceDelete();

        $this->info("Done. Site \"{$slug}\" fully removed.");

        return self::SUCCESS;
    }
}
