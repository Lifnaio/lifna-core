<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class CreateBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    // Pod backups wait on the Pod; see PodBackupService::JOB_TIMEOUT_SECONDS.
    public int $timeout = 1200;

    public function __construct(
        private readonly Site $site,
        private readonly Environment $environment,
        private readonly string $type = 'automated',
        private readonly ?int $userId = null,
        private readonly ?Backup $backup = null,
        private readonly ?int $actionId = null,
    ) {}

    public function handle(BackupService $backupService): void
    {
        $action = $this->actionId ? Action::find($this->actionId) : null;

        if ($this->backup instanceof Backup) {
            // The queue hands a job out again after its worker died; by then the backup may be closed.
            if (! in_array($this->backup->status, ['pending', 'running'], true)) {
                return;
            }
            $backupService->runBackup($this->backup, $action);

            return;
        }

        if ($this->type === 'manual') {
            $user = $this->userId ? User::find($this->userId) : null;

            if ($user) {
                $backupService->createManualBackup($this->site, $this->environment, $user);
            }

            return;
        }

        $backupService->createAutomatedBackup($this->site, $this->environment);
    }

    public function failed(?\Throwable $e): void
    {
        if (! $this->backup instanceof Backup) {
            return;
        }
        $backup = $this->backup->fresh();
        if (! $backup instanceof Backup) {
            return;
        }
        $reason = 'The backup stopped before it finished. Try again, and contact support if it keeps failing.';
        app(BackupService::class)->markAbandoned($backup, $reason);
        if ($this->actionId && ($action = Action::find($this->actionId)) && in_array($action->status, ['pending', 'running'], true)) {
            $action->fail('Backup failed: ' . $reason);
        }
    }
}
