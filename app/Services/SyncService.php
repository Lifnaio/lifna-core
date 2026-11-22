<?php

namespace App\Services;

use App\Jobs\SyncEnvironmentJob;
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
        $doCode = in_array($mode, ['full', 'code'], true);
        $doData = in_array($mode, ['full', 'data'], true);

        // Auto-clean any actions left running by a previously-killed worker on this env
        \App\Models\Action::where('environment_id', $target->id)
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

        if ($targetReady && $doData) {
            $progress(10, 'Backing up target (rollback safety)...', 'backup');
            $this->backupService->createPreSyncBackup($site, $target);
        }

        if ($doCode) {
            $progress(20, 'Syncing composer dependencies (modules)...', 'code');
            $codeResult = $this->provisioner->syncCodebase($source, $target);
            if (! $codeResult['success']) {
                $msg = 'Sync failed during codebase copy: ' . substr(trim((string) $codeResult['output']), -2000);
                if (($codeResult['exit_code'] ?? 0) !== 0) {
                    $msg .= ' (exit code ' . $codeResult['exit_code'] . ')';
                }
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
                $msg = 'Sync failed: source snapshot did not complete (' . $sourceSnapshot->status . ')';
                $target->update(['status' => 'active', 'health_message' => $msg]);
                $action->fail($msg);

                return;
            }

            $progress(55, 'Restoring database into target...', 'database');
            $dbResult = $this->provisioner->restoreDatabase($target, $sourceSnapshot->db_path);
            if (! $dbResult['success']) {
                $msg = 'Sync failed during database restore: ' . substr(trim((string) $dbResult['output']), -2000);
                $target->update(['status' => 'active', 'health_message' => $msg]);
                $action->fail($msg);

                return;
            }

            $progress(80, 'Restoring files into target...', 'files');
            $filesResult = $this->provisioner->restoreFiles($target, $sourceSnapshot->files_path);
            if (! $filesResult['success']) {
                $msg = 'Sync failed during files restore: ' . substr(trim((string) $filesResult['output']), -2000);
                $target->update(['status' => 'active', 'health_message' => $msg]);
                $action->fail($msg);

                return;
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

        $target->update([
            'status' => 'active',
            'health_ok' => true,
            'health_message' => "Sync ({$mode}) complete from {$source->name}.",
        ]);

        $action->succeed("Sync ({$mode}) complete from {$source->name}.");

        Log::info("Sync complete: {$source->slug} → {$target->slug}");
    }
}
