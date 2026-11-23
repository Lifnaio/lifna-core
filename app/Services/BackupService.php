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

            if ($this->shouldNotifyBackupFailure($backup->type)) {
                $recipients = \Spatie\Permission\Models\Role::where('name', 'admin')->exists()
                    ? User::role('admin')->get()
                    : collect();
                if ($site->user) {
                    $recipients->push($site->user);
                }
                $recipients->unique('id')->each->notify(new \App\Notifications\BackupFailedNotification($backup));
            }
        }

        $backup->refresh();

        return $backup;
    }

    private function createBackupRecord(Site $site, Environment $env, string $type, ?User $user, string $status): Backup
    {
        $tier = $this->retentionTier();
        $expiresAt = match ($tier) {
            'monthly' => now()->addMonths((int) config('lifna.backup.retention.monthly', 3)),
            'weekly' => now()->addWeeks((int) config('lifna.backup.retention.weekly', 4)),
            default => now()->addDays((int) config('lifna.backup.retention.daily', 7)),
        };

        /** @var Backup $backup */
        $backup = $site->backups()->create([
            'environment_id' => $env->id,
            'created_by' => $user?->id,
            'type' => $type,
            'retention_tier' => $tier,
            'status' => $status,
            'storage_disk' => 'local',
            'offsite_status' => config('lifna.backup.enabled') ? 'pending' : 'complete',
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

        $dbResult = $this->provisioner->dumpDatabase($env, $dbPath);
        if (! $dbResult['success']) {
            throw new \RuntimeException('Database dump failed: ' . trim((string) $dbResult['output']));
        }

        $filesResult = $this->provisioner->dumpFiles($env, $filesPath);
        if (! $filesResult['success']) {
            throw new \RuntimeException('Files dump failed: ' . trim((string) $filesResult['output']));
        }

        if (config('lifna.backup.enabled')) {
            $cryptor = app(BackupArchiveCryptor::class);
            $dbPath = $cryptor->encrypt($dbPath);
            $filesPath = $cryptor->encrypt($filesPath);
        }

        $sizeBytes = (file_exists($dbPath) ? filesize($dbPath) : 0) + (file_exists($filesPath) ? filesize($filesPath) : 0);
        $checksum = file_exists($dbPath) ? hash_file('sha256', $dbPath) : null;

        $backup->update([
            'status' => 'complete',
            'db_path' => $dbPath,
            'files_path' => $filesPath,
            'size_bytes' => $sizeBytes,
            'checksum' => $checksum,
        ]);

        if (config('lifna.backup.enabled')) {
            $this->verifyBackupIntegrity($backup->fresh());
            $sync = $this->syncCompletedBackupsOffsite($backup->id);
            if ($sync['failed'] > 0) {
                throw new \RuntimeException(implode('; ', $sync['messages']));
            }
        }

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
        // Pruning remains independently gated until an actual disposable-environment
        // restore has been recorded. Backups must not be the first recovery test.
        if (! config('lifna.backup.pruning_enabled') || ! Backup::whereNotNull('restore_tested_at')->exists()) {
            return 0;
        }

        $count = 0;
        $expired = Backup::where('status', 'complete')
            ->where('offsite_status', 'complete')
            ->whereNull('deleted_at')
            ->get();

        foreach ($expired as $backup) {
            if ($this->isRetentionPoint($backup)) {
                continue;
            }

            $this->deleteBackupFiles($backup);
            foreach ($backup->offsite_paths ?? [] as $remotePath) {
                Storage::disk($backup->storage_disk)->delete($remotePath);
            }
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
                    $remoteSize = Storage::disk($disk)->size($remotePath);
                    if ($remoteSize !== filesize($path)) {
                        throw new \RuntimeException("Remote {$kind} archive size does not match local archive.");
                    }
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

            if ($result['failed'] === 0) {
                $paths = [];
                foreach ($this->backupArchivePaths($backup) as $kind => $path) {
                    if ($path) {
                        $paths[$kind] = $this->offsiteBackupPath($backup, $kind, $path, $prefix);
                    }
                }
                $backup->update(['storage_disk' => $disk, 'offsite_status' => 'complete', 'offsite_paths' => $paths]);
            } else {
                $backup->update(['offsite_status' => 'failed']);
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

    public function verifyBackupIntegrity(Backup $backup): void
    {
        $cryptor = app(BackupArchiveCryptor::class);
        $checksums = [];
        foreach (['db_path' => 'db', 'files_path' => 'files'] as $field => $kind) {
            $materialized = $this->materializeForRestore($backup, $kind);
            try {
                $result = $kind === 'db'
                    ? $this->validateGzip($materialized['path'])
                    : $this->validateTar($materialized['path']);
                if (! $result) {
                    throw new \RuntimeException("Backup {$kind} archive failed its isolated integrity test.");
                }
                $checksums[] = hash_file('sha256', $materialized['encrypted_path']);
            } finally {
                $this->releaseMaterializedArchive($materialized);
            }
        }
        $backup->update([
            'integrity_checksum' => hash('sha256', implode('', $checksums)),
            'verified_at' => now(),
        ]);
    }

    /**
     * @return array{path:string,encrypted_path:string,temporary_paths:array<int,string>}
     */
    public function materializeForRestore(Backup $backup, string $kind): array
    {
        $field = $kind === 'db' ? 'db_path' : 'files_path';
        $path = $backup->$field;
        $temporaryPaths = [];
        if (! $path || ! is_file($path)) {
            $remote = $backup->offsite_paths[$kind] ?? null;
            if (! $remote || ! $backup->storage_disk) {
                throw new \RuntimeException("No {$kind} archive is available for backup #{$backup->id}.");
            }
            $path = tempnam(sys_get_temp_dir(), 'lifna-offsite-');
            if ($path === false) {
                throw new \RuntimeException('Could not allocate a recovery file.');
            }
            $temporaryPaths[] = $path;
            try {
                $stream = Storage::disk($backup->storage_disk)->readStream($remote);
                if (! is_resource($stream)) {
                    throw new \RuntimeException("Could not download {$kind} archive from offsite storage.");
                }
                $destination = fopen($path, 'wb');
                if (! is_resource($destination)) {
                    throw new \RuntimeException('Could not write downloaded backup archive.');
                }
                try {
                    stream_copy_to_stream($stream, $destination);
                } finally {
                    fclose($stream);
                    fclose($destination);
                }
            } catch (\Throwable $e) {
                @unlink($path);
                throw $e;
            }
        }

        $encryptedPath = $path;
        if (app(BackupArchiveCryptor::class)->isEncryptedFile($path)) {
            $plain = app(BackupArchiveCryptor::class)->decryptToTemporaryFile($path);
            $temporaryPaths[] = $plain;

            return ['path' => $plain, 'encrypted_path' => $encryptedPath, 'temporary_paths' => $temporaryPaths];
        }

        return ['path' => $path, 'encrypted_path' => $encryptedPath, 'temporary_paths' => $temporaryPaths];
    }

    /** @param array{path:string,encrypted_path:string,temporary_paths:array<int,string>} $archive */
    public function releaseMaterializedArchive(array $archive): void
    {
        foreach ($archive['temporary_paths'] as $path) {
            @unlink($path);
        }
    }

    private function validateGzip(string $path): bool
    {
        $handle = gzopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        while (! gzeof($handle)) {
            if (gzread($handle, 1024 * 1024) === false) {
                gzclose($handle);

                return false;
            }
        }
        gzclose($handle);

        return true;
    }

    private function validateTar(string $path): bool
    {
        try {
            $archive = new \PharData($path);

            return iterator_count($archive) >= 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function retentionTier(): string
    {
        $today = now();
        if ($today->isSameDay($today->copy()->startOfMonth())) {
            return 'monthly';
        }

        return $today->isMonday() ? 'weekly' : 'daily';
    }

    private function isRetentionPoint(Backup $backup): bool
    {
        $backups = Backup::query()
            ->where('environment_id', $backup->environment_id)
            ->where('status', 'complete')
            ->where('offsite_status', 'complete')
            ->whereNotNull('verified_at')
            ->latest('created_at')->get();
        $keep = $backups->take(1)->pluck('id'); // Never delete the only/latest known-good point.
        $limits = config('lifna.backup.retention');
        foreach ([
            'daily' => fn (Backup $item): string => $item->created_at->toDateString(),
            'weekly' => fn (Backup $item): string => $item->created_at->format('o-W'),
            'monthly' => fn (Backup $item): string => $item->created_at->format('Y-m'),
        ] as $period => $bucket) {
            $perBucket = $backups->unique($bucket)->take((int) $limits[$period]);
            $keep = $keep->merge($perBucket->pluck('id'));
        }

        return $keep->contains($backup->id);
    }
}
