<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ControlPlaneBackupService;
use Illuminate\Console\Command;

class BackupControlPlaneCommand extends Command
{
    protected $signature = 'lifna:backup-control-plane';

    protected $description = 'Create an encrypted, offsite logical backup of Lifna control-plane MariaDB';

    public function handle(ControlPlaneBackupService $backups): int
    {
        if (! config('lifna.backup.enabled')) {
            $this->warn('Production backups are disabled pending recovery-plan review.');

            return self::SUCCESS;
        }
        $backup = $backups->createBackup();
        $pruned = $backups->prune();
        $this->line("Control-plane backup #{$backup->id}: {$backup->status}");
        $this->line("Pruned {$pruned} control-plane backup(s).");

        return $backup->status === 'complete' ? self::SUCCESS : self::FAILURE;
    }
}
