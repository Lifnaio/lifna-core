<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DataTransferRefused;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Str;

/**
 * Puts a pushed database or files archive into an environment that isn't on a Pod, while the add-on waits.
 * DataTransferService does this for Pods. Both follow the same rules: Production has to be open, a checked
 * backup comes first, and it goes back when the site doesn't work with the new data.
 */
class DirectDataPush
{
    public function __construct(
        private readonly DataTransferService $transfers,
        private readonly BackupService $backups,
        private readonly SiteProvisioningService $provisioner,
        private readonly CdnPurgeService $cdn,
    ) {}

    /**
     * @param  'db'|'files'  $kind
     *
     * @throws DataTransferRefused when nothing was changed, or when the environment was put back
     */
    public function replace(Environment $env, Action $action, string $kind, string $archive): void
    {
        // The add-on hanging up must not stop this half-way through replacing a database.
        ignore_user_abort(true);
        set_time_limit(0);

        try {
            $this->transfers->refuseLockedOrUnprotected($env);
            $this->claim($env);
        } catch (DataTransferRefused $e) {
            throw $this->refusal($action, $kind, $e);
        }

        $health = null;
        try {
            $backup = $this->backUp($env, $action, $kind);
            $problem = $this->import($env, $kind, $archive);
            if ($problem !== null) {
                $undone = $this->putBack($env, $backup, $kind);
                $health = $undone === null ? null : "{$problem} Putting the site back also failed: {$undone} Restore backup #{$backup->id} from the Backups page.";

                throw new DataTransferRefused($health ?? "{$problem} {$env->label()} was put back to how it was before this push.", 422);
            }
            $this->cdn->purgeAfterProductionChange($env);
            $action->succeed(($kind === 'db' ? 'Database' : 'Files') . " replaced from DDEV. Backup #{$backup->id} was taken first.");
        } catch (DataTransferRefused $e) {
            throw $this->refusal($action, $kind, $e);
        } finally {
            Environment::whereKey($env->id)->where('status', 'syncing')->update(['status' => 'active', 'health_message' => $health === null ? null : Str::limit($health, 1000)]);
        }
    }

    /** @param  'db'|'files'  $kind */
    private function refusal(Action $action, string $kind, DataTransferRefused $e): DataTransferRefused
    {
        $message = $e->getMessage() . ($kind === 'files' ? $this->transfers->databaseLeftBehind($action) : '');
        $action->fail($message);

        return new DataTransferRefused($message, $e->status, $e);
    }

    // Taken in one step, so a deploy, a sync or another push can't start on the same environment.
    private function claim(Environment $env): void
    {
        if (Environment::whereKey($env->id)->where('status', 'active')->update(['status' => 'syncing', 'health_message' => 'Importing data from DDEV...']) !== 1) {
            throw new DataTransferRefused($env->status === 'paused'
                ? "{$env->label()} is paused. Start it with `ddev lifna spinup`, then try again."
                : "{$env->label()} is busy. Nothing was changed. Try again in a few minutes.");
        }
    }

    /** @param  'db'|'files'  $kind */
    private function backUp(Environment $env, Action $action, string $kind): Backup
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            throw new \LogicException("Environment {$env->id} has no site.");
        }
        $action->progress(15, "Backing up {$env->label()} first...");
        $backup = $this->backups->createPreSyncBackup($site, $env);
        if ($backup->status !== 'complete') {
            throw new DataTransferRefused('The backup taken before the import failed, so nothing was changed: ' . ($backup->failure_reason ?? 'unknown reason'));
        }
        if ($backup->verified_at === null) {
            try {
                $this->backups->verifyBackupIntegrity($backup);
            } catch (\Throwable $e) {
                report($e);

                throw new DataTransferRefused('The backup taken before the import could not be read back, so nothing was changed.', previous: $e);
            }
        }
        // If the worker dies from here on, the clean-up can name the backup that undoes it.
        $action->update(['metadata' => [...($action->metadata ?? []), 'backup_id' => $backup->id, 'ddev_kind' => $kind]]);
        $action->progress(50, 'Importing the upload...');

        return $backup;
    }

    /** @return ?string what went wrong */
    private function import(Environment $env, string $kind, string $archive): ?string
    {
        try {
            $result = $kind === 'db' ? $this->provisioner->restoreDatabase($env, $archive) : $this->provisioner->restoreFiles($env, $archive);
            if (! ($result['success'] ?? false)) {
                return 'The import failed' . $this->detail($result) . '.';
            }

            return $kind === 'db' ? $this->drupalProblem($env) : $this->transfers->drupalProblem($env);
        } catch (\Throwable $e) {
            report($e);

            return 'The import stopped unexpectedly.';
        }
    }

    private function drupalProblem(Environment $env): ?string
    {
        $this->provisioner->clearInstallPendingMarker($env);
        $repair = $this->provisioner->repairRuntimeConfig($env);
        if (! ($repair['success'] ?? false)) {
            return "Drupal's settings could not be updated for this data" . $this->detail($repair) . '.';
        }

        return $this->transfers->drupalProblem($env);
    }

    /** @return ?string why the backup could not go back */
    private function putBack(Environment $env, Backup $backup, string $kind): ?string
    {
        try {
            $archive = $this->backups->materializeForRestore($backup, $kind);
            try {
                $result = $kind === 'db' ? $this->provisioner->restoreDatabase($env, $archive['path']) : $this->provisioner->restoreFiles($env, $archive['path']);
            } finally {
                $this->backups->releaseMaterializedArchive($archive);
            }
            if (! ($result['success'] ?? false)) {
                return 'the backup was not accepted' . $this->detail($result) . '.';
            }
            $this->provisioner->runDrushCommand($env, 'cache:rebuild');

            return null;
        } catch (\Throwable $e) {
            report($e);

            return 'Lifna hit an unexpected error.';
        }
    }

    /** @param  array<mixed>  $result */
    private function detail(array $result): string
    {
        $output = is_string($result['output'] ?? null) ? trim($result['output']) : '';

        return $output === '' ? '' : ': ' . rtrim(Str::limit($output, DataTransferService::REASON_LENGTH), '.');
    }
}
