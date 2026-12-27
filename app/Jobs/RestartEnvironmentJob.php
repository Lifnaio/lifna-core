<?php

namespace App\Jobs;

use App\Exceptions\JobStoppedException;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Services\EnvironmentService;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Recreates one environment's container so it picks up changed settings. Runs on the
 * queue because a Pod restart can take many minutes, far longer than a web request lives.
 */
class RestartEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const array STEPS = [
        ['key' => 'recreate', 'label' => 'Recreating the environment with the new settings'],
        ['key' => 'health', 'label' => 'Checking the site responds'],
    ];

    public int $tries = 1;

    // A Pod restart can wait up to 15 minutes for the environment, plus the git and database steps before it.
    public int $timeout = 1500;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $environmentId,
        public readonly int $actionId,
        public readonly string $successMessage,
        public readonly string $failureMessage,
    ) {}

    public function handle(SiteProvisioningService $provisioner, EnvironmentService $environments): void
    {
        $action = Action::find($this->actionId);
        $env = Environment::find($this->environmentId);
        if (! $action instanceof Action || ! $action->isRunning()) {
            return;
        }
        if (! $env instanceof Environment || blank($env->server_path)) {
            $action->fail('The environment no longer exists, so there was nothing to restart.');

            return;
        }

        if ($environments->waitsForNextStart($env)) {
            $action->succeed("{$env->name} was not restarted. It gets the new settings when its preview next starts.");

            return;
        }

        $site = Site::query()->findOrFail($env->site_id);
        $action->update(['status' => 'running', 'started_at' => now()]);

        try {
            $action->startStep('recreate', 10, "Recreating {$env->name} with the new settings...");
            $ok = $provisioner->createEnvironment($site, $env);
            $env->refresh();
            if (! $ok) {
                $action->fail($env->health_message ?: $this->failureMessage);
                $this->settleSite($env);

                return;
            }
            $env->update(['status' => 'active', 'health_message' => null]);

            $action->startStep('health', 80, 'Checking the site responds...');
            // The container is already back, so a failed check is a warning, not a failed restart.
            try {
                $health = $provisioner->runHealthCheck($env);
                $env->recordHealth($health);
            } catch (\Throwable $e) {
                $health = ['success' => false, 'message' => $e->getMessage()];
            }
            if (($health['success'] ?? false) !== true) {
                $action->warnStep('health');
                $action->appendLog('Health check: ' . ($health['message'] ?? 'the site did not respond as expected.'));
            }

            $action->succeed($this->successMessage);
        } catch (\Throwable $e) {
            Log::error('RestartEnvironmentJob failed', ['env' => $env->slug, 'error' => $e->getMessage()]);
            $action->fail("{$this->failureMessage} {$e->getMessage()}");
        }

        $this->settleSite($env);
    }

    public function failed(?\Throwable $e): void
    {
        $action = Action::find($this->actionId);
        if ($action instanceof Action && $action->isRunning()) {
            $action->fail("{$this->failureMessage} " . ($e instanceof JobStoppedException
                ? $e->getMessage()
                : 'The restart did not finish within ' . intdiv($this->timeout, 60) . ' minutes.'));
        }
    }

    private function settleSite(Environment $env): void
    {
        $site = Site::query()->find($env->site_id);
        if ($site instanceof Site && ! $site->environments()->where('status', 'failed')->exists()) {
            $site->update(['status' => 'active']);
        }
    }
}
