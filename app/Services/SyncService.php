<?php

namespace App\Services;

use App\Jobs\SyncEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class SyncService
{
    public function __construct(
        private readonly BackupService $backupService,
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
        private readonly BuildCommandRunner $buildCommandRunner,
        private readonly CdnPurgeService $cdnPurge,
    ) {}

    /**
     * Queue a sync. Returns immediately so the UI can poll progress.
     * GDPR warning: syncing production data copies personal data to test environments.
     *
     * Modes:
     *   full — composer install + DB + files (default; used for fresh env clones)
     *   data — DB + files only (preserves existing modules)
     *   code — composer install only (preserves existing data)
     */
    public function sync(Site $site, Environment $source, Environment $target, User $user, bool $confirmed = false, string $mode = 'full'): array
    {
        if (! in_array($mode, ['full', 'data', 'code'], true)) {
            $mode = 'full';
        }

        if (! $confirmed) {
            $message = "Sync requires confirmation ({$mode} mode).";
            if ($source->isProduction() && $mode !== 'code') {
                $message .= ' WARNING: You are copying data from a live environment which may contain personal data. Ensure this is permitted under your data protection obligations.';
            }

            return ['status' => 'requires_confirmation', 'message' => $message];
        }

        $target->update([
            'status' => 'syncing',
            'health_message' => "Sync queued ({$mode}: {$source->name} → {$target->name})...",
        ]);

        SyncEnvironmentJob::dispatch($source, $target, $user->id, $mode)->onQueue('default');

        return [
            'status' => 'queued',
            'message' => "Sync started ({$mode}): {$source->name} → {$target->name}.",
        ];
    }

    /** Called by SyncEnvironmentJob — actually does the work. */
    public function runSync(Environment $source, Environment $target, ?User $user, string $mode = 'full'): void
    {
        $site = $target->site;

        // Auto-clean any actions left running by a previously-killed worker on this env
        Action::where('environment_id', $target->id)
            ->whereIn('status', ['pending', 'running'])
            ->where('updated_at', '<', now()->subMinutes(5))
            ->update([
                'status' => 'failed',
                'message' => 'Worker died — auto-cleanup before new sync.',
                'finished_at' => now(),
            ]);

        Log::info("Sync running ({$mode}): {$source->slug} → {$target->slug}");

        $action = $this->recorder->start('sync', $site, $target, $user, "Sync ({$mode}) from {$source->name}");
        $action->update(['metadata' => ['source_id' => $source->id, 'mode' => $mode]]);

        try {
            $this->performSync($source, $target, $user, $mode, $action);
        } catch (\Throwable $e) {
            // Without this the Action stays "running" forever once the job dies, e.g. on a Pod
            // that can't run a step yet.
            $msg = 'Sync failed: ' . $e->getMessage();
            $target->update(['status' => 'active', 'health_message' => substr($msg, 0, 60000)]);
            if ($action->refresh()->isRunning()) {
                $action->fail($msg);
            }

            throw $e;
        }
    }

    private function performSync(Environment $source, Environment $target, ?User $user, string $mode, Action $action): void
    {
        $site = $target->site;
        $doCode = in_array($mode, ['full', 'code'], true);
        $doData = in_array($mode, ['full', 'data'], true);

        $progress = function (int $pct, string $msg, ?string $step = null) use ($target, $action): void {
            $target->update(['health_message' => "{$pct}% — {$msg}"]);
            if ($step) {
                $action->startStep($step, $pct, $msg);
            } else {
                $action->progress($pct, $msg);
            }
        };

        $progress(5, 'Checking target environment...', 'prepare');
        $bootstrap = $this->provisioner->runDrushCommand($target, 'status --field=bootstrap');
        $targetReady = $bootstrap['success'] && stripos((string) $bootstrap['output'], 'Successful') !== false;

        if (($targetReady || $target->isProduction()) && $doData) {
            $progress(10, 'Backing up target (rollback safety)...', 'backup');
            $safety = $this->backupService->createPreSyncBackup($site, $target);
            if ($target->isProduction() && $safety->status !== 'complete') {
                $msg = 'The backup taken before the copy failed, so nothing was changed: ' . ($safety->failure_reason ?? 'unknown reason');
                $target->update(['status' => 'active', 'health_message' => null]);
                $action->fail($msg);

                return;
            }
        }

        if ($doCode) {
            $progress(20, 'Syncing composer dependencies (modules)...', 'code');
            $codeResult = $this->provisioner->syncCodebase($source, $target);
            if (! $codeResult['success']) {
                $output = trim((string) $codeResult['output']);
                $action->appendLog("--- Composer dependency sync ---\n" . ($output !== '' ? $output : 'No command output was captured.') . "\n");
                $msg = $this->codeSyncFailureMessage($target, $output, $codeResult['exit_code'] ?? null);
                $target->update(['status' => 'active', 'health_message' => $msg]);
                $action->fail($msg);

                return;
            }

            $buildResult = $this->buildCommandRunner->runForEnvironment(
                $target,
                function (string $line) use ($action): void {
                    $action->appendLog($line);
                },
                function (string $message) use ($progress): void {
                    $progress(30, $message);
                },
            );

            if (! $buildResult['success']) {
                $msg = (string) $buildResult['reason'];
                $target->update(['status' => 'active', 'health_message' => $msg]);
                $action->fail($msg);

                return;
            }
        }

        if ($doData) {
            $progress(35, 'Snapshotting source database & files...', 'snapshot');
            $sourceSnapshot = $this->backupService->createManualBackup($site, $source, $user ?? $site->user);

            if ($sourceSnapshot->status !== 'complete') {
                $reason = trim((string) $sourceSnapshot->notes);
                $msg = 'Sync failed: source snapshot did not complete (' . $sourceSnapshot->status . ')' . ($reason !== '' ? ': ' . $reason : '');
                $target->update(['status' => 'active', 'health_message' => $msg]);
                $action->fail($msg);

                return;
            }

            $pods = app(PodBackupService::class);
            if ($pods->handles($target) || $sourceSnapshot->isPodArchive()) {
                $progress(55, 'Restoring database & files into target on its Pod...', 'database');
                try {
                    if (! $pods->handles($target) || ! $sourceSnapshot->isPodArchive()) {
                        throw new \RuntimeException('Copying data between a Pod and a server that is not a Pod is not available yet.');
                    }
                    // A copy of production into a test environment is scrubbed further down.
                    $pods->restore($sourceSnapshot, $target, sanitisedAfter: $source->isProduction() && ! $target->isProduction());
                } catch (\Throwable $e) {
                    $msg = 'Sync failed: ' . $e->getMessage();
                    $target->update(['status' => 'active', 'health_message' => $msg]);
                    $action->fail($msg);

                    return;
                }
            } else {
                $progress(55, 'Restoring database into target...', 'database');
                $dbResult = $this->provisioner->restoreDatabase($target, $sourceSnapshot->db_path);
                if (! $dbResult['success']) {
                    $msg = $this->recordSyncCommandFailure($action, 'Database restore', 'The database could not be restored into this environment.', (string) $dbResult['output']);
                    $target->update(['status' => 'active', 'health_message' => $msg]);
                    $action->fail($msg);

                    return;
                }

                $progress(80, 'Restoring files into target...', 'files');
                $filesResult = $this->provisioner->restoreFiles($target, $sourceSnapshot->files_path);
                if (! $filesResult['success']) {
                    $msg = $this->recordSyncCommandFailure($action, 'Files restore', 'The files could not be restored into this environment.', (string) $filesResult['output']);
                    $target->update(['status' => 'active', 'health_message' => $msg]);
                    $action->fail($msg);

                    return;
                }
            }
        }

        $progress(95, 'Rebuilding caches & running database updates...', 'verify');
        $this->provisioner->runDrushCommand($target, 'updb -y');
        $cache = $this->provisioner->runDrushCommand($target, 'cache:rebuild');
        if ($cache['success']) {
            $purge = $this->cdnPurge->purgeAfterProductionChange($target);
            if ($purge['attempted']) {
                $action->appendLog($purge['message']);
            }
        }

        // Auto-sanitize PII when copying data INTO a non-prod env from prod.
        // Skipped for code-only syncs and for prod targets (sanitizer refuses prod anyway).
        if ($doData && $source->isProduction() && ! $target->isProduction()) {
            $progress(98, 'Sanitizing copied data (PII scrub)...');
            $sanitize = app(DatabaseSanitizerService::class)->sanitize($target);
            $action->update(['log' => ($action->log ?? '') . "\n--- Sanitize ---\n" . $sanitize['output']]);
        }

        $copied = match ($mode) {
            'data' => 'the database and files',
            'code' => 'the code',
            default => 'code, database and files',
        };
        $summary = "Copied {$copied} from {$source->label()}.";
        $target->update([
            'status' => 'active',
            'health_ok' => true,
            'health_message' => $summary,
        ]);

        $action->succeed($summary);

        Log::info("Sync complete: {$source->slug} → {$target->slug}");
    }

    private function codeSyncFailureMessage(Environment $target, string $output, int|string|null $exitCode): string
    {
        $normalisedOutput = strtolower($output);
        $technicalLogHint = ' Open the technical log for the Composer output and exit code.';

        if ($exitCode === 137 || $exitCode === '137' || str_contains($normalisedOutput, 'out of memory') || str_contains($normalisedOutput, 'killed')) {
            return 'Composer ran out of memory while preparing this branch. Increase the environment resources or reduce the dependency set, then retry.' . $technicalLogHint;
        }

        if (str_contains($normalisedOutput, 'your php version') || str_contains($normalisedOutput, 'does not satisfy') || str_contains($normalisedOutput, 'does not match')) {
            $phpVersion = $target->php_version ?: Site::query()->find($target->site_id)?->php_version ?: 'the configured version';

            return 'This branch’s dependencies are not compatible with PHP ' . $phpVersion . '.' . $technicalLogHint;
        }

        if (str_contains($normalisedOutput, 'lock file') || str_contains($normalisedOutput, 'compatible set of packages')) {
            return 'This branch’s composer.lock is out of date. Update it locally, commit the change, then retry.' . $technicalLogHint;
        }

        if (str_contains($normalisedOutput, 'could not download') || str_contains($normalisedOutput, 'curl error') || str_contains($normalisedOutput, 'network is unreachable') || str_contains($normalisedOutput, 'timed out')) {
            return 'Composer could not download dependencies. Retry the sync; if it persists, check the technical log.';
        }

        return 'Composer could not install this branch’s dependencies.' . $technicalLogHint;
    }

    private function recordSyncCommandFailure(Action $action, string $section, string $summary, string $output): string
    {
        $action->appendLog("--- {$section} ---\n" . (trim($output) !== '' ? trim($output) : 'No command output was captured.') . "\n");

        return $summary . ' Open the technical log for the command output.';
    }
}
