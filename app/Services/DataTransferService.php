<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DataTransferRefused;
use App\Jobs\RunDataTransferJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\DataTransfer;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Moves a database and public files between a developer's machine and an environment on a Pod.
 * Both sides use short-lived links to object storage, so the data never passes through Core.
 *
 * A push backs the environment up, tries the upload out on the Pod, and puts the backup back if the
 * site doesn't work with it. A pull of production is scrubbed on the Pod before it leaves.
 */
class DataTransferService
{
    public const string EXPORT_CAPABILITY = 'environment.export@1';

    public const string IMPORT_CAPABILITY = 'environment.import@1';

    public const array KINDS = ['db', 'files'];

    // Every part but the last must be the same size, and object storage takes at most 10,000 of them.
    public const int PART_BYTES = 64 * 1024 * 1024;

    public const int MAX_ARCHIVE_BYTES = 50 * 1024 * 1024 * 1024;

    public const int UPLOAD_WINDOW_MINUTES = 60;

    // Long enough for a big site on a slow connection. A client can ask for fresh links at any time.
    private const int LINK_TTL_MINUTES = 360;

    private const int KEEP_ARCHIVES_HOURS = 24;

    private const int POD_TIMEOUT_SECONDS = 1200;

    /** Short enough that what Lifna did about it still fits in the activity message. */
    public const int REASON_LENGTH = 200;

    /** How long after a database push its files push is still taken for the same `ddev push`. */
    private const int SAME_PUSH_MINUTES = 30;

    public function __construct(
        private readonly PodBackupService $pods,
        private readonly PodJobRunner $runner,
        private readonly BackupTransferUrls $urls,
        private readonly BackupService $backups,
        private readonly SiteProvisioningService $provisioner,
        private readonly DatabaseSanitizerService $sanitizer,
        private readonly ActionRecorder $recorder,
        private readonly OperationHeartbeat $heartbeat,
    ) {}

    public function handles(Environment $env): bool
    {
        return $this->pods->handles($env);
    }

    /** Whether this environment's Pod can copy data out by itself. */
    public function canExport(Environment $env): bool
    {
        return $this->handles($env) && $this->pods->blockerFor($env, self::EXPORT_CAPABILITY) === null;
    }

    /** Production always leaves scrubbed; copies of it in other environments were scrubbed when they were made. */
    public function scrubs(Environment $env): bool
    {
        return $env->isProduction();
    }

    /** Why this environment's data can't be replaced safely, or null when a backup can be taken and put back. */
    public function recoveryProblem(Environment $env): ?string
    {
        foreach ([PodBackupService::BACKUP_CAPABILITY, PodBackupService::RESTORE_CAPABILITY] as $capability) {
            if ($this->pods->blockerFor($env, $capability) !== null) {
                return "Lifna can't back up {$env->label()} at the moment, so its data can't be replaced. Its Backups page says why.";
            }
        }

        return null;
    }

    /** The two things every push needs, whichever way the environment is hosted. */
    public function refuseLockedOrUnprotected(Environment $env): void
    {
        if (! $env->acceptsDataUploads()) {
            throw new DataTransferRefused($this->lockedMessage($env), 403);
        }
        if (($problem = $this->recoveryProblem($env)) !== null) {
            throw new DataTransferRefused($problem);
        }
    }

    public function allowUploads(Environment $env, User $user): void
    {
        if (($problem = $this->recoveryProblem($env)) !== null) {
            throw new DataTransferRefused($problem);
        }
        $env->update(['data_uploads_allowed_until' => now()->addMinutes(self::UPLOAD_WINDOW_MINUTES)]);
        $this->recorder->start('audit', $this->siteOf($env), $env, $user, "Allowed uploads to {$env->name} for an hour")->succeed("Allowed uploads to {$env->name} for an hour");
    }

    public function stopUploads(Environment $env, User $user): void
    {
        $env->update(['data_uploads_allowed_until' => null]);
        $this->recorder->start('audit', $this->siteOf($env), $env, $user, "Turned off uploads to {$env->name}")->succeed("Turned off uploads to {$env->name}");
    }

    /**
     * @param  array<string, array{bytes: int, sha256: string}>  $archives
     * @param  array<string, mixed>  $metadata
     */
    public function startPush(Environment $env, User $user, array $archives, ?string $confirmation, array $metadata = []): DataTransfer
    {
        $site = $this->siteOf($env);
        $this->refuseUnlessReady($env, self::IMPORT_CAPABILITY);
        $this->refuseLockedOrUnprotected($env);
        $this->refuseUnconfirmedProduction($site, $env, $confirmation);

        $disk = config()->string('lifna.backup_offsite.disk');
        $transfer = $this->create($site, $env, $user, DataTransfer::PUSH, 'uploading', $disk);
        $stored = [];
        try {
            foreach ($archives as $kind => $archive) {
                $path = $this->path($transfer, $kind);
                $stored[$kind] = ['path' => $path, 'bytes' => $archive['bytes'], 'sha256' => $archive['sha256'], 'upload_id' => $this->urls->startParts($disk, $path)];
            }
        } finally {
            // Recorded even when a later one fails, so the clean-up finds what was started.
            $transfer->update(['archives' => $stored]);
        }
        $action = $this->recorder->start('data_push', $site, $env, $user, 'Waiting for the upload from DDEV...');
        $action->update(['status' => 'pending', 'metadata' => [...$metadata, 'data_transfer_id' => $transfer->id, 'ddev_kind' => implode(',', array_keys($archives))]]);
        $action->setSteps([
            ['key' => 'upload', 'label' => 'Uploading'],
            ['key' => 'backup', 'label' => "Backing up {$env->name}"],
            ['key' => 'import', 'label' => 'Checking and importing the upload'],
            ['key' => 'verify', 'label' => 'Checking that Drupal works'],
        ]);
        $action->startStep('upload', 5, 'Waiting for the upload from DDEV...');
        $transfer->update(['action_id' => $action->id]);

        return $transfer;
    }

    /**
     * Links for the parts that haven't arrived yet, so an interrupted upload carries on where it stopped.
     *
     * @return array<string, array{part_bytes: int, parts: list<array{number: int, bytes: int, url: string, headers?: array<string, string>}>}>
     */
    public function missingParts(DataTransfer $transfer): array
    {
        $uploads = [];
        foreach ($transfer->archives as $kind => $archive) {
            $uploadId = $archive['upload_id'] ?? null;
            $arrived = $uploadId === null ? null : $this->urls->arrivedParts($transfer->disk, $archive['path'], $uploadId);
            $parts = [];
            foreach ($arrived === null ? [] : $this->expectedParts($archive['bytes'] ?? 0) as $number => $bytes) {
                if (($arrived[$number]['bytes'] ?? null) !== $bytes) {
                    $parts[] = ['number' => $number, 'bytes' => $bytes, ...$this->urls->uploadPart($transfer->disk, $archive['path'], (string) $uploadId, $number, self::LINK_TTL_MINUTES)];
                }
            }
            $uploads[$kind] = ['part_bytes' => self::PART_BYTES, 'parts' => $parts];
        }

        return $uploads;
    }

    public function finishUpload(DataTransfer $transfer): void
    {
        if ($transfer->status !== 'uploading') {
            return;
        }
        $env = $transfer->environment;
        $this->refuseUnlessReady($env, self::IMPORT_CAPABILITY);
        $this->refuseLockedOrUnprotected($env);

        $archives = $transfer->archives;
        foreach ($archives as $kind => $archive) {
            $uploadId = $archive['upload_id'] ?? null;
            if ($uploadId === null) {
                continue;
            }
            $arrived = $this->urls->arrivedParts($transfer->disk, $archive['path'], $uploadId);
            if (array_map(fn (array $part): int => $part['bytes'], $arrived) !== $this->expectedParts($archive['bytes'] ?? 0)) {
                throw new DataTransferRefused('The upload is not complete. Run the command again to carry on.', 422);
            }
            $this->urls->finishParts($transfer->disk, $archive['path'], $uploadId, $arrived);
            $archives[$kind]['upload_id'] = null;
            $transfer->update(['archives' => $archives]);
        }

        // Taken in one step, so a deploy, a sync or another push can't start on the same site.
        $claimed = Environment::whereKey($env->id)->where('status', 'active')->update(['status' => 'syncing', 'health_message' => 'Importing data from DDEV...']);
        if ($claimed !== 1) {
            throw new DataTransferRefused("{$env->name} is busy. Run the command again in a few minutes.");
        }
        $transfer->action?->progress(20, 'Upload received.');
        $this->queue($transfer, 'backup');
    }

    /**
     * @param  list<string>  $kinds
     * @param  array<string, mixed>  $metadata
     */
    public function startPull(Environment $env, ?User $user, array $kinds, array $metadata = [], bool $wait = false): DataTransfer
    {
        $site = $this->siteOf($env);
        $this->refuseUnlessReady($env, self::EXPORT_CAPABILITY);

        $transfer = $this->create($site, $env, $user, DataTransfer::PULL, 'queued', config()->string('lifna.backup_offsite.disk'));
        $archives = [];
        foreach ($kinds as $kind) {
            $archives[$kind] = ['path' => $this->path($transfer, $kind)];
        }
        $action = $this->recorder->start('data_pull', $site, $env, $user, 'Copying data for DDEV...');
        $action->update(['metadata' => [...$metadata, 'data_transfer_id' => $transfer->id, 'kinds' => $kinds]]);
        $transfer->update(['archives' => $archives, 'action_id' => $action->id, 'stage' => 'export', 'scrubbed' => in_array('db', $kinds, true) && $this->scrubs($env)]);
        if ($wait) {
            $this->run($transfer, 'export');
        } else {
            $this->queue($transfer, 'export');
        }

        return $transfer->refresh();
    }

    /** @return array<string, array{url: string, bytes: int, sha256: string}> */
    public function downloads(DataTransfer $transfer): array
    {
        if ($transfer->direction !== DataTransfer::PULL || $transfer->status !== 'complete' || $transfer->archives_deleted_at !== null) {
            return [];
        }

        return array_map(fn (array $archive): array => [
            'url' => $this->urls->download($transfer->disk, $archive['path'])['url'],
            'bytes' => $archive['bytes'] ?? 0,
            'sha256' => $archive['sha256'] ?? '',
        ], $transfer->archives);
    }

    /** Runs one queued stage. Taking it is a single update, so a job the queue hands out twice does nothing the second time. */
    public function run(DataTransfer $transfer, string $stage): void
    {
        if (DataTransfer::whereKey($transfer->id)->where('status', 'queued')->where('stage', $stage)->update(['status' => 'running', 'updated_at' => now()]) !== 1) {
            return;
        }
        $transfer->refresh();
        $work = fn () => match ($stage) {
            'export' => $this->export($transfer),
            'backup' => $this->backUp($transfer),
            'import' => $this->import($transfer),
            'undo' => $this->undo($transfer),
            default => throw new \LogicException("Unknown transfer stage {$stage}."),
        };
        try {
            $transfer->action instanceof Action ? $this->heartbeat->during($transfer->action, $work) : $work();
        } catch (\Throwable $e) {
            report($e);
            $this->recover($transfer, $this->backups->failureReason($e));
        }
    }

    /** Closes a stage that stopped part-way. Only an import can have changed the site, so only that is undone. */
    public function recover(DataTransfer $transfer, string $reason = 'Lifna was interrupted, most likely by an update.'): void
    {
        $transfer->refresh();
        $claimed = DataTransfer::whereKey($transfer->id)->where('status', 'running')->where('stage', $transfer->stage)->update(['status' => 'recovering', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        match ($transfer->stage) {
            'import' => $this->queueUndo($transfer, $reason),
            'undo' => $this->fail($transfer, $this->undoFailedMessage($transfer, $reason)),
            default => $this->fail($transfer, "{$reason} Nothing on the site was changed."),
        };
    }

    /** @return int how many transfers were closed or cleaned up */
    public function sweep(): int
    {
        $count = 0;
        $stale = now()->subSeconds(OperationHeartbeat::STALE_AFTER_SECONDS);
        DataTransfer::where('status', 'running')
            ->where(fn ($query) => $query->whereHas('action', fn ($action) => $action->where('heartbeat_at', '<', $stale))
                ->orWhere('updated_at', '<', now()->subSeconds(self::POD_TIMEOUT_SECONDS * 2)))
            ->get()->each(function (DataTransfer $transfer) use (&$count): void {
                $this->recover($transfer);
                $count++;
            });

        DataTransfer::whereNull('archives_deleted_at')->where('expires_at', '<', now())->whereNotIn('status', ['running', 'recovering'])
            ->get()->each(function (DataTransfer $transfer) use (&$count): void {
                if ($transfer->status === 'uploading') {
                    $transfer->action?->fail('The upload was never finished. Nothing on the site was changed.');
                    $transfer->update(['status' => 'expired']);
                } elseif ($transfer->status === 'queued') {
                    $this->fail($transfer, 'Lifna never got to this transfer. Try again.');
                }
                $this->deleteArchives($transfer);
                $count++;
            });

        return $count;
    }

    public function deleteArchives(DataTransfer $transfer): void
    {
        if ($transfer->archives_deleted_at !== null) {
            return;
        }
        foreach ($transfer->archives as $archive) {
            if (($archive['upload_id'] ?? null) !== null) {
                $this->urls->abandonParts($transfer->disk, $archive['path'], $archive['upload_id']);
            }
            if (! Storage::disk($transfer->disk)->delete($archive['path'])) {
                throw new \RuntimeException("DDEV transfer #{$transfer->id} could not be deleted from storage.");
            }
        }
        $transfer->update(['archives_deleted_at' => now()]);
    }

    private function export(DataTransfer $transfer): void
    {
        $env = $transfer->environment;
        $params = [
            'site' => $transfer->site->slug,
            'container' => $this->provisioner->containerNameFor($env),
            'uploads' => array_map(fn (array $archive): array => $this->urls->upload($transfer->disk, $archive['path']), $transfer->archives),
        ];
        if ($transfer->scrubbed) {
            $params['scrub'] = ['rules' => $this->sanitizer->resolveRules($env)];
        }
        $run = $this->runner->run($this->serverOf($env), 'environment.export', $params, $env, self::POD_TIMEOUT_SECONDS, idempotent: false);
        if (! $run['success']) {
            $this->fail($transfer, 'The copy could not be made: ' . $run['error']);

            return;
        }

        $archives = $transfer->archives;
        foreach ($archives as $kind => $archive) {
            $reported = $run['result'][$kind] ?? null;
            $bytes = is_array($reported) ? ($reported['bytes'] ?? null) : null;
            $sha = is_array($reported) ? ($reported['sha256'] ?? null) : null;
            // Trust storage, not the Pod's word, that the whole archive arrived.
            if (! is_int($bytes) || ! is_string($sha) || Storage::disk($transfer->disk)->size($archive['path']) !== $bytes) {
                throw new \RuntimeException("The {$kind} copy did not arrive in storage.");
            }
            $archives[$kind] = [...$archive, 'bytes' => $bytes, 'sha256' => $sha];
        }
        $transfer->update(['archives' => $archives, 'status' => 'complete']);
        $scrub = $run['result']['scrub'] ?? null;
        if (is_array($scrub)) {
            $transfer->action?->update(['metadata' => [...($transfer->action->metadata ?? []), 'scrub' => $scrub]]);
        }
        $transfer->action?->succeed($transfer->scrubbed ? 'Copied for DDEV, with personal data removed.' : 'Copied for DDEV.');
    }

    private function backUp(DataTransfer $transfer): void
    {
        $transfer->action?->startStep('backup', 25, "Backing up {$transfer->environment->name} first...");
        $backup = $this->backups->createPreSyncBackup($transfer->site, $transfer->environment);
        if ($backup->status !== 'complete') {
            $this->fail($transfer, 'The backup taken before the import failed, so nothing was changed: ' . ($backup->failure_reason ?? 'unknown reason'));

            return;
        }
        $transfer->update(['backup_id' => $backup->id]);
        $transfer->action?->update(['metadata' => [...($transfer->action->metadata ?? []), 'backup_id' => $backup->id]]);
        $this->queue($transfer, 'import');
    }

    private function import(DataTransfer $transfer): void
    {
        $env = $transfer->environment;
        $transfer->action?->startStep('import', 55, 'Checking and importing the upload...');
        $run = $this->runner->run($this->serverOf($env), 'environment.import', [
            'site' => $transfer->site->slug,
            'container' => $this->provisioner->containerNameFor($env),
            'downloads' => array_map(fn (array $archive): array => $this->urls->download($transfer->disk, $archive['path']) + [
                'sha256' => $archive['sha256'] ?? '',
                'bytes' => $archive['bytes'] ?? 0,
            ], $transfer->archives),
        ], $env, self::POD_TIMEOUT_SECONDS, idempotent: false);
        if (! $run['success']) {
            // Anything short of the Pod's word that it changed nothing means the backup goes back.
            if (($run['result']['changed'] ?? null) === false) {
                $error = (string) $run['error'];
                $this->fail($transfer, (str_contains($error, 'nothing was changed') ? 'The upload was refused: ' : 'The upload was refused and nothing was changed: ') . $error);
            } else {
                $this->queueUndo($transfer, 'The import failed: ' . Str::limit((string) $run['error'], self::REASON_LENGTH));
            }

            return;
        }

        $transfer->action?->startStep('verify', 85, 'Checking that Drupal works...');
        $problem = $this->drupalProblem($env);
        if ($problem !== null) {
            $this->queueUndo($transfer, $problem);

            return;
        }
        $this->release($transfer, 'Data imported from DDEV.');
        app(CdnPurgeService::class)->purgeAfterProductionChange($env);
        $transfer->update(['status' => 'complete', 'stage' => null]);
        $transfer->action?->succeed("Data imported from DDEV. Backup #{$transfer->backup_id} was taken first.");
        $this->deleteArchives($transfer);
    }

    /** Why the site doesn't work with the data it was just given, or null when it does. */
    public function drupalProblem(Environment $env): ?string
    {
        $bootstrap = $this->provisioner->runDrushCommand($env, 'status --field=bootstrap');
        if (! ($bootstrap['success'] ?? false) || ! str_contains((string) ($bootstrap['output'] ?? ''), 'Successful')) {
            return "Drupal didn't start with this data. The code on this environment may not match your local code.";
        }
        foreach (['updb -y' => 'run the database updates its code needs', 'cache:rebuild' => 'rebuild its caches'] as $command => $purpose) {
            $run = $this->provisioner->runDrushCommand($env, $command);
            if (! ($run['success'] ?? false)) {
                return "Drupal could not {$purpose} with this data: " . Str::limit(trim((string) ($run['output'] ?? '')), self::REASON_LENGTH);
            }
        }
        $status = $this->provisioner->runHealthCheck($env)['http_status'] ?? 0;

        // Anything else can be how the site is set up, such as a front page that asks people to log in.
        return is_int($status) && $status >= 500 ? "The site's front page failed with this data (HTTP {$status})." : null;
    }

    private function queueUndo(DataTransfer $transfer, string $reason): void
    {
        $transfer->update(['error' => $reason]);
        $transfer->action?->appendLog($reason);
        $this->queue($transfer, 'undo');
    }

    private function undo(DataTransfer $transfer): void
    {
        $env = $transfer->environment;
        $reason = (string) $transfer->error;
        $transfer->action?->progress(90, 'Putting the backup back...');
        $backup = $transfer->backup;
        if (! $backup instanceof Backup) {
            throw new \RuntimeException('The backup taken before the import is gone.');
        }
        $this->pods->restore($backup, $env);
        $this->provisioner->runDrushCommand($env, 'cache:rebuild');
        $this->fail($transfer, "{$reason} {$env->name} was put back to how it was before the push.");
    }

    private function undoFailedMessage(DataTransfer $transfer, string $reason): string
    {
        return "{$transfer->error} Putting the site back also failed: {$reason} Restore backup #{$transfer->backup_id} from the Backups page.";
    }

    /**
     * DDEV sends the database and then the files, as two pushes. When the files fail, the database from the same
     * run is already in place, so the site has new content without its files. Says so, and how to put it right.
     */
    public function databaseLeftBehind(Action $filesPush): string
    {
        $before = Action::query()->where('environment_id', $filesPush->environment_id)->where('id', '<', $filesPush->id)
            ->whereIn('type', ['data_push', 'sync', 'restore'])
            ->latest('id')->first();
        $backupId = $before?->metadata['backup_id'] ?? null;
        if (! $before instanceof Action || ! is_int($backupId) || $before->status !== 'success' || $before->user_id !== $filesPush->user_id
            || ($before->metadata['ddev_kind'] ?? null) !== 'db' || $before->finished_at?->isBefore(($filesPush->started_at ?? now())->copy()->subMinutes(self::SAME_PUSH_MINUTES)) === true) {
            return '';
        }

        return " The database you pushed just before is still in place, so it may not match the files. Run `ddev push lifna --skip-db` to send the files again, or restore backup #{$backupId} from the Backups page to undo both.";
    }

    private function fail(DataTransfer $transfer, string $message): void
    {
        if ($transfer->direction === DataTransfer::PUSH && $transfer->action instanceof Action && array_keys($transfer->archives) === ['files']) {
            $message .= $this->databaseLeftBehind($transfer->action);
        }
        $transfer->update(['status' => 'failed', 'error' => Str::limit($message, 4000)]);
        $transfer->action?->fail($message);
        if ($transfer->direction === DataTransfer::PUSH) {
            $this->release($transfer, $transfer->stage === 'undo' ? $message : null);
        }
        $this->deleteArchives($transfer);
    }

    private function release(DataTransfer $transfer, ?string $healthMessage): void
    {
        Environment::whereKey($transfer->environment_id)->where('status', 'syncing')->update(['status' => 'active', 'health_message' => $healthMessage === null ? null : Str::limit($healthMessage, 1000)]);
    }

    private function queue(DataTransfer $transfer, string $stage): void
    {
        $transfer->update(['status' => 'queued', 'stage' => $stage]);
        // The backups worker, because these wait on a Pod for as long as a backup does.
        RunDataTransferJob::dispatch($transfer, $stage)->onQueue('backups')->afterCommit();
    }

    private function refuseUnlessReady(Environment $env, string $capability): void
    {
        if ($env->status !== 'active') {
            throw new DataTransferRefused($env->status === 'paused'
                ? "{$env->name} is paused. Start it with `ddev lifna spinup`, then try again."
                : "{$env->name} is busy ({$env->status}). Try again in a few minutes.");
        }
        $server = $env->server;
        if ($server instanceof Server && ! in_array($capability, $server->capabilities ?? [], true)) {
            throw new DataTransferRefused("The server {$env->name} runs on needs a newer version of the Lifna agent for this. Lifna updates servers by itself, so try again later.");
        }
        if (($blocker = $this->pods->blockerFor($env, $capability)) !== null) {
            throw new DataTransferRefused($blocker);
        }
    }

    private function refuseUnconfirmedProduction(Site $site, Environment $env, ?string $confirmation): void
    {
        if ($env->isProduction() && $confirmation !== "{$site->slug}/{$env->slug}") {
            throw new DataTransferRefused("{$env->name} is production. Confirm the push by naming {$site->slug}/{$env->slug}.", 422);
        }
    }

    private function lockedMessage(Environment $env): string
    {
        return "Uploads to {$env->label()} are off, so nothing was changed. The site's owner can allow them for an hour at " . route('exports.create', [$this->siteOf($env)->slug, 'tab' => 'import', 'env' => $env->slug]) . '.';
    }

    /** @return array<int, int> bytes by part number */
    private function expectedParts(int $bytes): array
    {
        $parts = [];
        for ($number = 1; $bytes > 0; $number++) {
            $parts[$number] = min($bytes, self::PART_BYTES);
            $bytes -= self::PART_BYTES;
        }

        return $parts;
    }

    private function create(Site $site, Environment $env, ?User $user, string $direction, string $status, string $disk): DataTransfer
    {
        return DataTransfer::create([
            'site_id' => $site->id,
            'environment_id' => $env->id,
            'user_id' => $user?->id,
            'direction' => $direction,
            'status' => $status,
            'disk' => $disk,
            'archives' => [],
            'expires_at' => now()->addHours(self::KEEP_ARCHIVES_HOURS),
        ]);
    }

    private function path(DataTransfer $transfer, string $kind): string
    {
        return "lifna-transfers/{$transfer->ulid}/" . ($kind === 'db' ? 'db.sql.gz' : 'files.tar.gz');
    }

    private function siteOf(Environment $env): Site
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            throw new \LogicException("Environment {$env->id} has no site.");
        }

        return $site;
    }

    private function serverOf(Environment $env): Server
    {
        $server = $env->server;
        if (! $server instanceof Server) {
            throw new \LogicException("Environment {$env->id} has no server.");
        }

        return $server;
    }
}
