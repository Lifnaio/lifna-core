<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

class SyncBackupsOffsiteCommand extends Command
{
    protected $signature = 'lifna:sync-backups-offsite {--backup= : Sync one backup ID only}';

    protected $description = 'Mirror completed local backup archives to the configured offsite disk';

    public function handle(BackupService $backups): int
    {
        $result = $backups->syncCompletedBackupsOffsite(
            backupId: $this->option('backup') ? (int) $this->option('backup') : null,
        );

        foreach ($result['messages'] as $message) {
            $this->line($message);
        }

        $this->info("Synced {$result['synced']} backup file(s); skipped {$result['skipped']}; failed {$result['failed']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
