<?php

namespace App\Jobs;

use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Services\ActionRecorder;
use App\Services\BackupService;
use App\Services\PodBackupService;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RestoreBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        private readonly Backup $backup,
        private readonly Environment $target,
        private readonly int $userId,
        private readonly ?int $actionId = null,
    ) {}

    public function handle(SiteProvisioningService $provisioner, ActionRecorder $recorder, BackupService $backups): void
    {
        $action = $this->actionId ? Action::find($this->actionId) : null;
        $action?->update(['status' => 'running', 'started_at' => $action->started_at ?? now()]);

        if ($this->backup->site_id !== $this->target->site_id) {
            $action?->fail('A backup can only be restored to the site it was taken from.');

            return;
        }

        $dbArchive = null;
        $filesArchive = null;
        try {
            $action?->progress(10, 'Backing up target before overwrite (rollback safety)...');
            // Take a fresh pre-restore backup of the target so the user can roll back
            // A site that is broken may not back up, and that must not stand in the way of repairing it.
            $safety = $backups->createPreSyncBackup($this->target->site, $this->target);
            if ($safety->status !== 'complete') {
                $action?->appendLog('The data being replaced could not be backed up first: ' . ($safety->failure_reason ?? 'unknown reason') . "\n");
            }

            $action?->progress(35, 'Verifying restore archives...');
            $backups->verifyBackupIntegrity($this->backup);

            $pods = app(PodBackupService::class);
            // A test environment's own backup was scrubbed when its data first arrived, so a Pod only scrubs another environment's.
            $scrub = ! $this->target->isProduction() && (! $pods->handles($this->target) || $this->backup->environment_id !== $this->target->id);
            if ($pods->handles($this->target)) {
                // Personal data must not land where it can't be scrubbed, so prove SQL works before the restore.
                if ($scrub && ! $provisioner->runSqlOnDrupalDb($this->target, 'SELECT 1;')['success']) {
                    throw new \RuntimeException('Lifna could not reach the database of ' . $this->target->label() . ' to remove personal data afterwards, so nothing was restored.');
                }
                // The Pod fetches the sealed archives itself and checks them before it touches the site.
                $action?->progress(40, 'Restoring database and files into ' . $this->target->name . ' on its Pod...');
                $pods->restore($this->backup, $this->target, sanitisedAfter: $scrub);
            } else {
                $dbArchive = $backups->materializeForRestore($this->backup, 'db');
                $filesArchive = $backups->materializeForRestore($this->backup, 'files');

                $action?->progress(40, 'Restoring database into ' . $this->target->name . '...');
                $db = $provisioner->restoreDatabase($this->target, $dbArchive['path']);
                if (! $db['success']) {
                    $action?->fail('Database restore failed: ' . substr(trim((string) $db['output']), -2000));

                    return;
                }

                $action?->progress(75, 'Restoring files into ' . $this->target->name . '...');
                $files = $provisioner->restoreFiles($this->target, $filesArchive['path']);
                if (! $files['success']) {
                    $action?->fail('Files restore failed: ' . substr(trim((string) $files['output']), -2000));

                    return;
                }
            }

            $action?->progress(90, 'Rebuilding caches...');
            $cache = $provisioner->runDrushCommand($this->target, 'cache:rebuild');
            if ($cache['success']) {
                $purge = app(\App\Services\CdnPurgeService::class)->purgeAfterProductionChange($this->target);
                if ($purge['attempted']) {
                    $action?->appendLog($purge['message']);
                }
            }

            // Auto-sanitize when restoring INTO a non-prod env. The backup may originate
            // from production, and sanitizer refuses prod targets anyway as a safety belt.
            if ($scrub) {
                $action?->progress(95, 'Sanitizing restored data (PII scrub)...');
                $sanitize = app(\App\Services\DatabaseSanitizerService::class)->sanitize($this->target);
                $action?->update(['log' => ($action->log ?? '') . "\n--- Sanitize ---\n" . $sanitize['output']]);
                if ($sanitize['applied'] === 0 && $sanitize['skipped'] > 0) {
                    $message = 'The backup was restored, but personal data could not be removed from it. Use Remove personal data on ' . $this->target->label() . ' before anyone opens it.';
                    $this->target->update(['status' => 'active', 'health_message' => $message]);
                    $action?->fail($message);

                    return;
                }
            }

            $this->target->update([
                'status' => 'active',
                'health_message' => 'Restored from backup #' . $this->backup->id,
            ]);
            // A clean restore into a non-production environment is the recovery exercise
            // that unlocks tiered pruning (see docs/production-backup-recovery-plan.md).
            if ($cache['success'] && ! $this->target->isProduction()) {
                $this->backup->update(['restore_tested_at' => now()]);
            }
            $action?->succeed('Restore complete from backup #' . $this->backup->id . '.');
        } catch (\Throwable $e) {
            Log::error('Restore failed', ['backup_id' => $this->backup->id, 'error' => $e->getMessage()]);
            $action?->fail('Restore error: ' . $e->getMessage());
        } finally {
            if (is_array($dbArchive)) {
                $backups->releaseMaterializedArchive($dbArchive);
            }
            if (is_array($filesArchive)) {
                $backups->releaseMaterializedArchive($filesArchive);
            }
        }
    }
}
