<?php

namespace App\Console\Commands;

use App\Jobs\CreateBackupJob;
use App\Models\Site;
use App\Services\BackupService;
use Illuminate\Console\Command;

class BackupSitesCommand extends Command
{
    protected $signature = 'lifna:backup-sites {--site=}';

    protected $description = 'Run daily automated backups for all active sites';

    public function handle(BackupService $backupService): int
    {
        if (! config('lifna.backup.enabled')) {
            $this->warn('Production backups are disabled pending recovery-plan review.');

            return self::SUCCESS;
        }
        $query = Site::where('status', 'active');

        if ($siteSlug = $this->option('site')) {
            $query->where('slug', $siteSlug);
        }

        $sites = $query->with('environments')->get();
        $count = 0;

        foreach ($sites as $site) {
            $env = $site->productionEnvironment;
            if (! $env) {
                continue;
            }

            CreateBackupJob::dispatch($site, $env)->onQueue('backups');
            $count++;
            $this->line("Queued backup for: {$site->slug}");
        }

        // Clean up expired backups
        $expired = $backupService->deleteExpiredBackups();
        $this->line("Cleaned up {$expired} expired backup(s).");

        $this->info("Queued {$count} backup job(s).");

        return self::SUCCESS;
    }
}
