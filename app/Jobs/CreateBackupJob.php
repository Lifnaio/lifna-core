<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Environment;
use App\Models\Site;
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

    public int $timeout = 300;

    public function __construct(
        private readonly Site $site,
        private readonly Environment $environment,
    ) {}

    public function handle(BackupService $backupService): void
    {
        $backupService->createAutomatedBackup($this->site, $this->environment);
    }
}
