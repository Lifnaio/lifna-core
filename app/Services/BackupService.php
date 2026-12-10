<?php

namespace App\Services;

use App\Jobs\CreateBackupJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class BackupService
{
    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    public function createManualBackup(Site $site, Environment $env, User $user): Backup
    {
        return $this->createBackup($site, $env, 'manual', $user);
    }

    public function queueManualBackup(Site $site, Environment $env, User $user): Backup
    {
        $backup = $this->createBackupRecord($site, $env, 'manual', $user, 'pending');
        $action = app(ActionRecorder::class)
            ->start('backup', $site, $env, $user, "Backup #{$backup->id} queued for {$env->name}.");
        $action->update([
            'status' => 'pending',
            'message' => "Backup #{$backup->id} queued.",
            'metadata' => ['backup_id' => $backup->id],
        ]);

        CreateBackupJob::dispatch($site, $env, 'manual', $user->id, $backup, $action->id)->onQueue('backups');

        return $backup;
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
        $backup = $this->createBackupRecord($site, $env, $type, $user, 'running');

        return $this->runBackup($backup);
    }

    public function runBackup(Backup $backup, ?Action $action = null): Backup
    {
        $backup->loadMissing(['site.user', 'environment']);
        $site = $backup->site;
        $env = $backup->environment;
        if (! $site instanceof Site || ! $env instanceof Environment) {
            throw new \RuntimeException("Backup #{$backup->id} is missing its site or environment.");
        }

        $backup->update(['status' => 'running']);
        $action?->progress(10, "Creating {$backup->type} backup for {$env->name}...");

        try {
            $this->performBackup($backup, $site, $env);
            $action?->succeed("Backup #{$backup->id} completed.");
        } catch (\Throwable $e) {
            $backup->update([
                'status' => 'failed',
                'notes' => trim($e->getMessage()),
            ]);
            $action?->fail('Backup failed: ' . $e->getMessage());
            Log::error('Backup failed', ['backup_id' => $backup->id, 'error' => $e->getMessage()]);

            if ($this->shouldNotifyBackupFailure($backup->type) && $owner = $site->user) {
                $owner->notify(new \App\Notifications\BackupFailedNotification($backup));
            }
        }

        $backup->refresh();

        return $backup;
    }

    private function createBackupRecord(Site $site, Environment $env, string $type, ?User $user, string $status): Backup
    {
        $expiresAt = now()->addDays(config('lifna.backup_retention_days', 5));

        /** @var Backup $backup */
        $backup = $site->backups()->create([
            'environment_id' => $env->id,
            'created_by' => $user?->id,
            'type' => $type,
            'status' => $status,
            'storage_disk' => 'local',
            'expires_at' => $expiresAt,
        ]);

        return $backup;
    }

    private function performBackup(Backup $backup, Site $site, Environment $env): void
    {
        $basePath = config('lifna.backups_path') . '/' . $site->slug . '/' . $env->slug;
        $timestamp = now()->format('YmdHis');

        @mkdir($basePath, 0755, true);

        $dbPath = $basePath . '/db_' . $timestamp . '.sql.gz';
        $filesPath = $basePath . '/files_' . $timestamp . '.tar.gz';

        try {
            $dbResult = $this->provisioner->dumpDatabase($env, $dbPath);
            if (! $dbResult['success']) {
                throw new \RuntimeException('Database dump failed: ' . trim((string) $dbResult['output']));
            }

            $filesResult = $this->provisioner->dumpFiles($env, $filesPath);
            if (! $filesResult['success']) {
                throw new \RuntimeException('Files dump failed: ' . trim((string) $filesResult['output']));
            }
        } catch (\Throwable $e) {
            // A failed backup never records its paths, so retention can't find these later.
            foreach ([$dbPath, $filesPath] as $partial) {
                if (file_exists($partial)) {
                    @unlink($partial);
                }
            }

            throw $e;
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

    private function shouldNotifyBackupFailure(string $type): bool
    {
        return ! in_array($type, ['pre_deploy', 'pre_sync'], true);
    }

    public function restoreBackup(Backup $backup, Environment $targetEnv, ?User $user = null): Action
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
        $configuredRetention = config('lifna.backup_retention_days', 5);
        $retentionDays = is_numeric($configuredRetention) ? (int) $configuredRetention : 5;
        $retentionCutoff = now()->subDays($retentionDays);
        // Site deletion marks rows 'deleted' without removing their files, so match on
        // deleted_at_storage rather than status.
        $expired = Backup::whereNull('deleted_at_storage')
            ->where(function ($query) use ($retentionCutoff): void {
                $query
                    ->where('status', 'deleted')
                    ->orWhere('expires_at', '<', now())
                    ->orWhere('created_at', '<', $retentionCutoff);
            })
            ->withTrashed()
            ->get();

        foreach ($expired as $backup) {
            $this->discardBackup($backup);
            $count++;
        }

        $this->deleteOrphanedBackupFiles($retentionCutoff);

        return $count;
    }

    public function discardBackup(Backup $backup): void
    {
        $this->deleteBackupFiles($backup);
        $backup->update(['status' => 'deleted', 'deleted_at_storage' => now()]);
        if (! $backup->trashed()) {
            $backup->delete();
        }
    }

    /**
     * Archives whose Backup row is gone (force-deleted sites, crashed jobs) are
     * invisible to the row-based cleanup above and would otherwise stay forever.
     */
    public function deleteOrphanedBackupFiles(\DateTimeInterface $olderThan): int
    {
        $root = config('lifna.backups_path');
        if (! is_string($root) || $root === '' || ! is_dir($root)) {
            return 0;
        }

        $referenced = [];
        Backup::query()
            ->whereNull('deleted_at_storage')
            ->select(['id', 'db_path', 'files_path', 'private_files_path'])
            ->chunkById(500, function ($backups) use (&$referenced): void {
                foreach ($backups as $backup) {
                    foreach ($this->backupArchivePaths($backup) as $path) {
                        if (is_string($path) && $path !== '') {
                            $referenced[$path] = true;
                        }
                    }
                }
            });

        $deleted = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            if (! $file->isFile()) {
                continue;
            }
            if (! preg_match('/^(db|files|private_files)_\d{14}\.(sql|tar)\.gz$/', $file->getFilename())) {
                continue;
            }
            if (isset($referenced[$file->getPathname()])) {
                continue;
            }
            if ($file->getMTime() >= $olderThan->getTimestamp()) {
                continue;
            }
            if (@unlink($file->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function deleteBackupFiles(Backup $backup): void
    {
        foreach (['db_path', 'files_path', 'private_files_path'] as $field) {
            if ($backup->$field && file_exists($backup->$field)) {
                @unlink($backup->$field);
            }
        }
    }

    /**
     * Keep local files as the restore source, but mirror archives to S3/Object
     * Storage so a host loss is recoverable.
     *
     * @return array{synced:int,skipped:int,failed:int,messages:array<int,string>}
     */
    public function syncCompletedBackupsOffsite(?int $backupId = null): array
    {
        $disk = config('lifna.backup_offsite.disk');
        $prefix = trim((string) config('lifna.backup_offsite.prefix', 'lifna-backups'), '/');

        if (! $disk) {
            return [
                'synced' => 0,
                'skipped' => 0,
                'failed' => 0,
                'messages' => ['Offsite backup disk is not configured. Set LIFNA_BACKUP_OFFSITE_DISK=s3 in production.'],
            ];
        }

        $result = ['synced' => 0, 'skipped' => 0, 'failed' => 0, 'messages' => []];
        $query = Backup::query()
            ->where('status', 'complete')
            ->with(['site', 'environment']);

        if ($backupId !== null) {
            $query->whereKey($backupId);
        }

        foreach ($query->get() as $backup) {
            foreach ($this->backupArchivePaths($backup) as $kind => $path) {
                if (! $path) {
                    $result['skipped']++;

                    continue;
                }

                if (! is_file($path)) {
                    $result['failed']++;
                    $result['messages'][] = "Missing {$kind} archive for backup #{$backup->id}: {$path}";

                    continue;
                }

                $remotePath = $this->offsiteBackupPath($backup, $kind, $path, $prefix);
                $stream = fopen($path, 'rb');

                try {
                    Storage::disk($disk)->put($remotePath, $stream);
                    $result['synced']++;
                    $result['messages'][] = "Synced backup #{$backup->id} {$kind} to {$disk}:{$remotePath}";
                } catch (\Throwable $e) {
                    $result['failed']++;
                    $result['messages'][] = "Failed backup #{$backup->id} {$kind}: {$e->getMessage()}";
                    Log::error('Offsite backup sync failed', [
                        'backup_id' => $backup->id,
                        'kind' => $kind,
                        'disk' => $disk,
                        'remote_path' => $remotePath,
                        'error' => $e->getMessage(),
                    ]);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }
        }

        if ($backupId !== null && $query->count() === 0) {
            $result['failed']++;
            $result['messages'][] = "No completed backup found for #{$backupId}.";
        }

        return $result;
    }

    /**
     * @return array{db:?string,files:?string,private_files:?string}
     */
    private function backupArchivePaths(Backup $backup): array
    {
        return [
            'db' => $backup->db_path,
            'files' => $backup->files_path,
            'private_files' => $backup->private_files_path,
        ];
    }

    private function offsiteBackupPath(Backup $backup, string $kind, string $path, string $prefix): string
    {
        $site = $backup->site?->slug ?? 'unknown-site';
        $environment = $backup->environment?->slug ?? 'unknown-env';
        $filename = basename($path);

        return trim("{$prefix}/{$site}/{$environment}/{$backup->id}/{$kind}/{$filename}", '/');
    }
}
