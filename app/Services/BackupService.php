<?php

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Jobs\CreateBackupJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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

    /** $verify false leaves the archive check to the caller, for when a site is waiting in maintenance mode. */
    public function createPreSyncBackup(Site $site, Environment $env, bool $verify = true): Backup
    {
        return $this->createBackup($site, $env, 'pre_sync', verify: $verify);
    }

    /**
     * @param  list<string>  $kinds
     * @param  ?list<array{name: string, sql: string}>  $scrubRules
     */
    public function createExportSnapshot(Site $site, Environment $env, array $kinds = PodBackupService::RESTORE_POINT, ?array $scrubRules = null): Backup
    {
        return $this->runBackup($this->createBackupRecord($site, $env, 'export', null, 'running'), kinds: $kinds, scrubRules: $scrubRules);
    }

    private function createBackup(Site $site, Environment $env, string $type, ?User $user = null, bool $verify = true): Backup
    {
        $backup = $this->createBackupRecord($site, $env, $type, $user, 'running');

        return $this->runBackup($backup, verify: $verify);
    }

    /**
     * @param  list<string>  $kinds
     * @param  ?list<array{name: string, sql: string}>  $scrubRules
     */
    public function runBackup(Backup $backup, ?Action $action = null, bool $verify = true, array $kinds = PodBackupService::RESTORE_POINT, ?array $scrubRules = null): Backup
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
            app(OperationHeartbeat::class)->during($backup, fn () => $this->performBackup($backup, $site, $env, $verify, $kinds, $scrubRules));
            $action?->succeed("Backup #{$backup->id} completed.");
        } catch (\Throwable $e) {
            $backup->update([
                'status' => 'failed',
                // notes is a 255-character column; a longer write would throw and leave the backup running.
                'notes' => Str::limit(trim($e->getMessage()), 250),
                'failure_reason' => $this->failureReason($e),
            ]);
            $action?->fail('Backup failed: ' . $e->getMessage());
            Log::error('Backup failed', ['backup_id' => $backup->id, 'error' => $e->getMessage()]);

            if ($this->shouldNotifyBackupFailure($backup->type)) {
                $recipients = User::administrators();
                if ($site->user instanceof User) {
                    $recipients->push($site->user);
                }
                Notification::send($recipients->unique('id'), new \App\Notifications\BackupFailedNotification($backup));
            }
        }

        $backup->refresh();

        return $backup;
    }

    private function createBackupRecord(Site $site, Environment $env, string $type, ?User $user, string $status): Backup
    {
        $tier = $this->retentionTier();
        $expiresAt = match ($tier) {
            'monthly' => now()->addMonths(config()->integer('lifna.backup.retention.monthly', 3)),
            'weekly' => now()->addWeeks(config()->integer('lifna.backup.retention.weekly', 4)),
            default => now()->addDays(config()->integer('lifna.backup.retention.daily', 7)),
        };

        /** @var Backup $backup */
        $backup = $site->backups()->create([
            'environment_id' => $env->id,
            'created_by' => $user?->id,
            'type' => $type,
            'retention_tier' => $tier,
            'status' => $status,
            'storage_disk' => 'local',
            'offsite_status' => 'pending',
            'expires_at' => $expiresAt,
        ]);

        return $backup;
    }

    /**
     * @param  list<string>  $kinds
     * @param  ?list<array{name: string, sql: string}>  $scrubRules
     */
    private function performBackup(Backup $backup, Site $site, Environment $env, bool $verify, array $kinds, ?array $scrubRules): void
    {
        $pods = app(PodBackupService::class);
        if ($pods->handles($env)) {
            $pods->backup($backup, $site, $env, $kinds, $scrubRules);
            // Proves the archives in storage decrypt and unpack before anyone relies on them.
            if ($verify) {
                $this->verifyBackupIntegrity($backup->refresh(), $kinds);
            }
            // An export's copy is thrown away once it has been read, so it doesn't count as a backup.
            if ($backup->type !== 'export') {
                $site->update(['last_backup_at' => now()]);
            }

            return;
        }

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
            $this->verifyBackupIntegrity($backup->refresh());
            // An upload failure must not mark a good local archive as failed: failed
            // backups are never retried or pruned. The hourly sync retries instead.
            $sync = $this->syncCompletedBackupsOffsite($backup->id);
            if ($sync['failed'] > 0) {
                Log::warning('Backup stored locally; offsite upload will be retried', [
                    'backup_id' => $backup->id,
                    'messages' => $sync['messages'],
                ]);
            }
        }

        $site->update(['last_backup_at' => now()]);
    }

    /** Marks a backup whose job died before runBackup could record the outcome. */
    public function markAbandoned(Backup $backup, string $reason): void
    {
        if (! in_array($backup->status, ['pending', 'running'], true)) {
            return;
        }
        $backup->update(['status' => 'failed', 'notes' => Str::limit($reason, 250), 'failure_reason' => $reason]);
    }

    /** Closes a backup whose worker is gone. Backups only read the site, so nothing on it needs checking. */
    public function recordInterruption(Backup $backup): void
    {
        $reason = 'The backup was interrupted, most likely because Lifna itself was being updated. Nothing on the site was changed. Take the backup again.';
        $this->markAbandoned($backup, $reason);
        $backup->update(['heartbeat_at' => null]);

        Action::where('type', 'backup')->where('environment_id', $backup->environment_id)
            ->where('metadata->backup_id', $backup->id)
            ->whereIn('status', ['pending', 'running'])
            ->get()
            ->each(fn (Action $action) => $action->fail($reason));
    }

    public function failureReason(\Throwable $e): string
    {
        // Only messages Lifna writes itself are shown. Subclasses of RuntimeException (PDO, HTTP
        // clients, Symfony) can carry hostnames, SQL or credentials, so they get a generic reason.
        $own = $e::class === \RuntimeException::class || $e instanceof ServerExecutionUnavailableException;
        $message = $own ? trim($e->getMessage()) : '';

        return $message === '' ? 'Lifna hit an unexpected error while taking the backup.' : Str::limit($message, 1000);
    }

    private function shouldNotifyBackupFailure(string $type): bool
    {
        return ! in_array($type, ['pre_deploy', 'pre_sync', 'export'], true);
    }

    public function restoreBackup(Backup $backup, Environment $targetEnv, ?User $user = null): Action
    {
        if ($backup->site_id !== $targetEnv->site_id) {
            throw new \InvalidArgumentException('A backup can only be restored to the site it was taken from.');
        }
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
        if (! config('lifna.backup.enabled')) {
            return $this->deleteBackupsOutsideRetentionWindow();
        }

        // Site deletion and orphaned archives aren't recovery points, so they're
        // cleaned up regardless of the pruning gate below.
        $count = 0;
        $markedDeleted = Backup::withTrashed()
            ->where('status', 'deleted')
            ->whereNull('deleted_at_storage')
            ->get();
        foreach ($markedDeleted as $backup) {
            $this->discardBackup($backup);
            $count++;
        }
        $this->deleteOrphanedBackupFiles($this->retentionWindowCutoff());

        // Tiered pruning stays gated until an actual disposable-environment
        // restore has been recorded. Backups must not be the first recovery test.
        if (! config('lifna.backup.pruning_enabled') || ! Backup::whereNotNull('restore_tested_at')->exists()) {
            return $count;
        }

        $candidates = Backup::where('status', 'complete')
            ->where('offsite_status', 'complete')
            ->whereNotNull('verified_at')
            ->whereNull('deleted_at')
            ->latest('created_at')
            ->get();

        foreach ($candidates->groupBy('environment_id') as $environmentBackups) {
            $keep = $this->retentionPointIds($environmentBackups);

            foreach ($environmentBackups->whereNotIn('id', $keep) as $backup) {
                $this->discardBackup($backup);
                $count++;
            }
        }

        return $count;
    }

    private function deleteBackupsOutsideRetentionWindow(): int
    {
        $count = 0;
        $retentionCutoff = $this->retentionWindowCutoff();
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

    private function retentionWindowCutoff(): \Carbon\CarbonInterface
    {
        $configuredRetention = config('lifna.backup_retention_days', 5);
        $retentionDays = is_numeric($configuredRetention) ? (int) $configuredRetention : 5;

        return now()->subDays($retentionDays);
    }

    public function discardBackup(Backup $backup): void
    {
        $this->deleteOffsiteArchives($backup);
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
            if (! preg_match('/^(db|files|private_files)_\d{14}\.(sql|tar)\.gz(\.enc)?$/', $file->getFilename())) {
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

    private function deleteOffsiteArchives(Backup $backup): void
    {
        foreach ($backup->offsite_paths ?? [] as $path) {
            // Some disks return false instead of throwing. Either way the row must keep pointing at the archive.
            if (! Storage::disk($backup->storage_disk)->delete($path)) {
                throw new \RuntimeException("Backup #{$backup->id} could not be deleted from storage.");
            }
        }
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

        if (! is_string($disk) || $disk === '') {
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
        } else {
            // The sync runs hourly; re-uploading every archive each hour would be wasteful.
            $query->where('offsite_status', '!=', 'complete');
        }

        foreach ($query->get() as $backup) {
            $failedBefore = $result['failed'];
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

            if ($result['failed'] === $failedBefore) {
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

    /** @param  list<string>  $kinds */
    public function verifyBackupIntegrity(Backup $backup, array $kinds = PodBackupService::RESTORE_POINT): void
    {
        $checksums = [];
        foreach ($kinds as $kind) {
            $inspector = new BackupArchiveInspector;
            $checksums[] = $this->streamArchive($backup, $kind, $inspector->push(...));
            if (! ($kind === 'db' ? $inspector->isGzip() : $inspector->isGzippedTar())) {
                throw new \RuntimeException("Backup {$kind} archive failed its isolated integrity test.");
            }
        }
        $backup->update([
            'integrity_checksum' => hash('sha256', implode('', $checksums)),
            'verified_at' => now(),
        ]);
    }

    /**
     * Hands over an archive's decrypted contents a chunk at a time, straight from where it is stored.
     * Queue workers have little disk space, so an archive must not be copied there just to read it.
     *
     * @param  callable(string): mixed  $consumer
     * @return string the SHA-256 of the archive as stored
     */
    public function streamArchive(Backup $backup, string $kind, callable $consumer): string
    {
        $path = match ($kind) {
            'db' => $backup->db_path,
            'files' => $backup->files_path,
            default => null,
        };
        if (is_string($path) && is_file($path)) {
            $input = fopen($path, 'rb');
        } else {
            $remote = $backup->offsite_paths[$kind] ?? null;
            if ($remote === null || $remote === '' || ! $backup->storage_disk) {
                throw new \RuntimeException("No {$kind} archive is available for backup #{$backup->id}.");
            }
            $input = StoredObjectStream::open($backup->storage_disk, $remote);
        }
        if (! is_resource($input)) {
            throw new \RuntimeException("Could not read the {$kind} archive of backup #{$backup->id}.");
        }

        $hash = hash_init('sha256');
        try {
            app(BackupArchiveCryptor::class)->readEach($input, $consumer, static function (string $stored) use ($hash): void {
                hash_update($hash, $stored);
            });
        } finally {
            fclose($input);
        }

        return hash_final($hash);
    }

    /**
     * @return array{path:string,encrypted_path:string,temporary_paths:array<int,string>}
     */
    public function materializeForRestore(Backup $backup, string $kind): array
    {
        $path = $kind === 'db' ? $backup->db_path : $backup->files_path;
        $temporaryPaths = [];
        if (! is_string($path) || ! is_file($path)) {
            $remote = $backup->offsite_paths[$kind] ?? null;
            if ($remote === null || $remote === '' || ! $backup->storage_disk) {
                throw new \RuntimeException("No {$kind} archive is available for backup #{$backup->id}.");
            }
            $path = tempnam(sys_get_temp_dir(), 'lifna-offsite-');
            if ($path === false) {
                throw new \RuntimeException('Could not allocate a recovery file.');
            }
            $temporaryPaths[] = $path;
            try {
                $stream = StoredObjectStream::open($backup->storage_disk, $remote);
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

    private function retentionTier(): string
    {
        $today = now();
        if ($today->isSameDay($today->copy()->startOfMonth())) {
            return 'monthly';
        }

        return $today->isMonday() ? 'weekly' : 'daily';
    }

    /**
     * @param  \Illuminate\Support\Collection<array-key, Backup>  $backups  newest first, one environment
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function retentionPointIds(\Illuminate\Support\Collection $backups): \Illuminate\Support\Collection
    {
        // Never delete the latest known-good point.
        $keep = $backups->take(1)->pluck('id');
        foreach ([
            'daily' => fn (Backup $item): string => (string) $item->created_at?->toDateString(),
            'weekly' => fn (Backup $item): string => (string) $item->created_at?->format('o-W'),
            'monthly' => fn (Backup $item): string => (string) $item->created_at?->format('Y-m'),
        ] as $period => $bucket) {
            $keep = $keep->merge($backups->unique($bucket)->take(config()->integer("lifna.backup.retention.{$period}"))->pluck('id'));
        }

        return $keep->unique()->values();
    }
}
