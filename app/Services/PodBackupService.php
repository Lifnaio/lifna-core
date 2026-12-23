<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Backup;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Backups for environments on Pods. The Pod seals each archive with a key derived for that
 * backup alone and uploads it straight to offsite storage, so archives never pass through
 * Core and there is no local copy: offsite is the only copy, which is why it's required.
 */
class PodBackupService
{
    public const string BACKUP_CAPABILITY = 'environment.backup@1';

    public const string RESTORE_CAPABILITY = 'environment.restore@1';

    // Older agents read any PHP notice or drush error during their database check as "no database".
    private const string DATABASE_CHECK_FIXED_IN = '0.3.5';

    private const string NO_DATABASE_ERROR = 'no MariaDB database yet';

    // Outcomes that stay the same however often the backup is retried. Pods report errors as text only.
    private const array LASTING_FAILURES = [
        self::NO_DATABASE_ERROR,
        'needs updating to v' . self::DATABASE_CHECK_FIXED_IN,
        'database driver, not MariaDB',
        'finished without reporting the database driver',
        'Backups on Pods need',
        'older agent without backups',
    ];

    // Below CreateBackupJob's timeout, which must stay below the queue's retry_after.
    private const int JOB_TIMEOUT_SECONDS = 900;

    public function __construct(
        private readonly PodJobRunner $runner,
        private readonly BackupArchiveCryptor $cryptor,
        private readonly BackupTransferUrls $urls,
    ) {}

    public function handles(Environment $env): bool
    {
        // A demo has no real Pods to reach; its backups go through the mock provisioner like everything else.
        if (DemoMode::enabled()) {
            return false;
        }

        $server = $env->server;

        return $server instanceof Server && ! $server->isLocal();
    }

    /** Why this Core can't take Pod backups at all, or null when it can. */
    public function configurationProblem(): ?string
    {
        if (! config('lifna.backup.enabled')) {
            return 'Backups on Pods need LIFNA_BACKUPS_ENABLED=true.';
        }
        try {
            $this->cryptor->podArchiveKey(1);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        $disk = config('lifna.backup_offsite.disk');
        if (! is_string($disk) || $disk === '' || ! array_key_exists($disk, (array) config('filesystems.disks'))) {
            return 'Backups on Pods need LIFNA_BACKUP_OFFSITE_DISK set to an S3-compatible disk.';
        }
        if (! $this->urls->supports($disk)) {
            return "Backups on Pods need LIFNA_BACKUP_OFFSITE_DISK to be S3-compatible object storage, and {$disk} is not.";
        }

        return null;
    }

    /** Why this environment can't be backed up right now, or null when it can. */
    public function blockerFor(Environment $env, string $capability = self::BACKUP_CAPABILITY): ?string
    {
        if (! $this->handles($env)) {
            return null;
        }
        if (($problem = $this->configurationProblem()) !== null) {
            return $problem;
        }
        $server = $env->server;
        if (! $server instanceof Server || ! in_array($capability, $server->capabilities ?? [], true)) {
            return 'This Pod runs an older agent without backups. Update lifna-pod on the server.';
        }

        return null;
    }

    public function backup(Backup $backup, Site $site, Environment $env): void
    {
        if (($blocker = $this->blockerFor($env)) !== null) {
            throw new RuntimeException($blocker);
        }
        $disk = config()->string('lifna.backup_offsite.disk');
        $stamp = now()->format('YmdHis');
        $paths = [
            'db' => $this->path($backup, $site, $env, 'db', "db_{$stamp}.sql.gz.enc"),
            'files' => $this->path($backup, $site, $env, 'files', "files_{$stamp}.tar.gz.enc"),
        ];

        $run = $this->runner->run($this->serverOf($env), 'environment.backup', [
            'site' => $site->slug,
            'container' => app(SiteProvisioningService::class)->containerNameFor($env),
            'key' => base64_encode($this->cryptor->podArchiveKey($backup->id)),
            'key_id' => $backup->id,
            'uploads' => array_map(fn (string $path): array => $this->urls->upload($disk, $path), $paths),
        ], $env, self::JOB_TIMEOUT_SECONDS, idempotent: false);
        if (! $run['success']) {
            throw new RuntimeException($this->explainFailure($this->serverOf($env), (string) $run['error']));
        }

        $checksums = [];
        $size = 0;
        foreach ($paths as $kind => $path) {
            $reported = $run['result'][$kind] ?? null;
            $sha = is_array($reported) ? ($reported['sha256'] ?? null) : null;
            $bytes = is_array($reported) ? ($reported['bytes'] ?? null) : null;
            if (! is_string($sha) || preg_match('/^[a-f0-9]{64}$/', $sha) !== 1 || ! is_int($bytes)) {
                throw new RuntimeException("The Pod did not report the {$kind} archive.");
            }
            // Trust storage, not the Pod's word, that the whole archive arrived.
            if (Storage::disk($disk)->size($path) !== $bytes) {
                throw new RuntimeException("The {$kind} archive in offsite storage is not the size the Pod uploaded.");
            }
            $checksums[$kind] = $sha;
            $size += $bytes;
        }

        $backup->update([
            'status' => 'complete',
            'storage_disk' => $disk,
            'offsite_status' => 'complete',
            'offsite_paths' => $paths,
            'db_path' => null,
            'files_path' => null,
            'size_bytes' => $size,
            'checksum' => $checksums['db'],
            'archive_checksums' => $checksums,
        ]);
    }

    /** Whether a backup that failed for this reason will keep failing until a person changes something. */
    public static function isLastingFailure(string $reason): bool
    {
        return Str::contains($reason, self::LASTING_FAILURES);
    }

    private function explainFailure(Server $server, string $error): string
    {
        $version = ltrim((string) $server->pod_version, 'v');
        if (str_contains($error, self::NO_DATABASE_ERROR) && $version !== '' && ! str_contains($version, '-dev')
            && version_compare($version, self::DATABASE_CHECK_FIXED_IN, '<')) {
            return "The Pod could not check this site's database. Its agent is v{$version}, which can say a database is missing when it is not. The agent needs updating to v" . self::DATABASE_CHECK_FIXED_IN . ' or newer.';
        }

        return 'The Pod could not take the backup: ' . $error;
    }

    /** @param  bool  $sanitisedAfter  the caller scrubs personal data once the restore lands (a sync from production) */
    public function restore(Backup $backup, Environment $target, bool $sanitisedAfter = false): void
    {
        if (! $backup->isPodArchive() || ! $backup->storage_disk || ! is_array($backup->offsite_paths)) {
            throw new RuntimeException('Only backups taken on a Pod can be restored onto a Pod.');
        }
        if (($blocker = $this->blockerFor($target, self::RESTORE_CAPABILITY)) !== null) {
            throw new RuntimeException($blocker);
        }
        $site = $target->site;
        if (! $site instanceof Site || $backup->site_id !== $site->id) {
            throw new RuntimeException('A backup can only be restored into its own site.');
        }
        // Core scrubs personal data when another environment's data lands in a test environment,
        // and that needs SQL access Pods don't offer yet.
        if ($backup->environment_id !== $target->id && ! $target->isProduction() && ! $sanitisedAfter) {
            throw new RuntimeException('Pods can restore a backup into its own environment or production, not into another test environment yet.');
        }

        $downloads = [];
        foreach (['db', 'files'] as $kind) {
            $path = $backup->offsite_paths[$kind] ?? null;
            $sha = $backup->archive_checksums[$kind] ?? null;
            if (! is_string($path) || ! is_string($sha)) {
                throw new RuntimeException("Backup #{$backup->id} has no {$kind} archive.");
            }
            $downloads[$kind] = $this->urls->download($backup->storage_disk, $path) + ['sha256' => $sha];
        }

        $run = $this->runner->run($this->serverOf($target), 'environment.restore', [
            'site' => $site->slug,
            'container' => app(SiteProvisioningService::class)->containerNameFor($target),
            'key' => base64_encode($this->cryptor->podArchiveKey($backup->id)),
            'key_id' => $backup->id,
            'downloads' => $downloads,
        ], $target, self::JOB_TIMEOUT_SECONDS, idempotent: false);
        if (! $run['success']) {
            throw new RuntimeException('The Pod could not restore the backup: ' . $run['error']);
        }
    }

    /** Removes a Pod backup's archives; offsite is its only copy. */
    public function deleteArchives(Backup $backup): void
    {
        if (! $backup->isPodArchive() || ! $backup->storage_disk) {
            return;
        }
        foreach ($backup->offsite_paths ?? [] as $path) {
            Storage::disk($backup->storage_disk)->delete($path);
        }
    }

    private function path(Backup $backup, Site $site, Environment $env, string $kind, string $file): string
    {
        $prefix = trim(config()->string('lifna.backup_offsite.prefix', 'lifna-backups'), '/');

        return trim("{$prefix}/{$site->slug}/{$env->slug}/{$backup->id}/{$kind}/{$file}", '/');
    }

    private function serverOf(Environment $env): Server
    {
        $server = $env->server;
        if (! $server instanceof Server || $server->isLocal()) {
            throw new \LogicException("Environment {$env->id} is not hosted on a Pod.");
        }

        return $server;
    }
}
