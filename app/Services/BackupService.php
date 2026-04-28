<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class BackupService
{
    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    public function createManualBackup(Site $site, Environment $env, User $user): Backup
    {
        return $this->createBackup($site, $env, 'manual', $user);
    }

    public function createAutomatedBackup(Site $site, Environment $env): Backup
    {
        return $this->createBackup($site, $env, 'automated');
    }

    public function createPreDeployBackup(Site $site, Environment $env): Backup
    {
        return $this->createBackup($site, $env, 'pre_deploy');
    }

    public function createPreSyncBackup(Site $site, Environment $env): Backup
    {
        return $this->createBackup($site, $env, 'pre_sync');
    }

    private function createBackup(Site $site, Environment $env, string $type, ?User $user = null): Backup
    {
        $expiresAt = now()->addDays(config('lifna.backup_retention_days', 30));

        $backup = $site->backups()->create([
            'environment_id' => $env->id,
            'created_by' => $user?->id,
            'type' => $type,
            'status' => 'running',
            'storage_disk' => 'local',
            'expires_at' => $expiresAt,
        ]);

        try {
            $this->performBackup($backup, $site, $env);
        } catch (\Throwable $e) {
            $backup->update(['status' => 'failed']);
            Log::error('Backup failed', ['backup_id' => $backup->id, 'error' => $e->getMessage()]);

            if ($owner = $site->user) {
                $owner->notify(new \App\Notifications\BackupFailedNotification($backup));
            }
        }

        return $backup->fresh();
    }

    private function performBackup(Backup $backup, Site $site, Environment $env): void
    {
        $basePath = config('lifna.backups_path') . '/' . $site->slug . '/' . $env->slug;
        $timestamp = now()->format('YmdHis');

        @mkdir($basePath, 0755, true);

        $dbPath = $basePath . '/db_' . $timestamp . '.sql.gz';
        $filesPath = $basePath . '/files_' . $timestamp . '.tar.gz';

        $dbResult = $this->provisioner->dumpDatabase($env, $dbPath);
        if (! $dbResult['success']) {
            throw new \RuntimeException('Database dump failed: ' . trim($dbResult['output']));
        }

        $filesResult = $this->provisioner->dumpFiles($env, $filesPath);
        if (! $filesResult['success']) {
            throw new \RuntimeException('Files dump failed: ' . trim($filesResult['output']));
        }

        $sizeBytes = (file_exists($dbPath) ? filesize($dbPath) : 0)
            + (file_exists($filesPath) ? filesize($filesPath) : 0);
        $checksum = file_exists($dbPath) ? md5_file($dbPath) : null;

        $backup->update([
            'status' => 'complete',
            'db_path' => $dbPath,
            'files_path' => $filesPath,
            'size_bytes' => $sizeBytes,
            'checksum' => $checksum,
        ]);

        $site->update(['last_backup_at' => now()]);
    }

    public function restoreBackup(Backup $backup, Environment $targetEnv, ?User $user = null): \App\Models\Action
    {
        Log::info("Restoring backup {$backup->id} to environment {$targetEnv->name}");

        $action = app(ActionRecorder::class)
            ->start('restore', $targetEnv->site, $targetEnv, $user, "Restore backup #{$backup->id} → {$targetEnv->name}");
        $action->update(['status' => 'pending', 'message' => 'Restore queued.']);

        $targetEnv->update(['status' => 'syncing', 'health_message' => 'Restore queued...']);

        \App\Jobs\RestoreBackupJob::dispatch($backup, $targetEnv, $user?->id ?? $backup->site->user_id, $action->id)
            ->onQueue('default');

        return $action;
    }

    public function deleteExpiredBackups(): int
    {
        $count = 0;
        $expired = Backup::where('status', 'complete')
            ->where('expires_at', '<', now())
            ->whereNull('deleted_at')
            ->get();

        foreach ($expired as $backup) {
            $this->deleteBackupFiles($backup);
            $backup->update(['status' => 'deleted', 'deleted_at_storage' => now()]);
            $backup->delete();
            $count++;
        }

        return $count;
    }

    private function deleteBackupFiles(Backup $backup): void
    {
        foreach (['db_path', 'files_path', 'private_files_path'] as $field) {
            if ($backup->$field && file_exists($backup->$field)) {
                @unlink($backup->$field);
            }
        }
    }
}
