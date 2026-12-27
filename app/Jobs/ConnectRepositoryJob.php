<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Action;
use App\Models\Site;
use App\Services\RepositoryConnectionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ConnectRepositoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Fetching a large repository, committing each environment and backing up production can take a while.
    public int $timeout = 1500;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $siteId,
        public readonly int $actionId,
        public readonly ?string $encryptedToken = null,
    ) {}

    public function handle(RepositoryConnectionService $connections): void
    {
        $action = Action::find($this->actionId);
        $site = Site::find($this->siteId);
        if (! $action instanceof Action || ! $action->isRunning()) {
            return;
        }
        if (! $site instanceof Site) {
            $action->fail('The site no longer exists.');

            return;
        }

        $token = $this->encryptedToken === null ? null : decrypt($this->encryptedToken);
        $connections->run($site, $action, is_string($token) ? $token : null);
    }

    public function failed(?Throwable $e): void
    {
        $action = Action::find($this->actionId);
        $site = Site::find($this->siteId);
        if ($action instanceof Action && $site instanceof Site && $action->isRunning()) {
            app(RepositoryConnectionService::class)->abandon($site, $action, 'Connecting the repository stopped unexpectedly: ' . ($e?->getMessage() ?? 'unknown error'));
        }
    }
}
