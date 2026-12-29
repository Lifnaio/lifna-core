<?php

namespace App\Jobs;

use App\Exceptions\JobStoppedException;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PodJob;
use App\Services\ActionRecorder;
use App\Services\PodJobService;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CreateEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const int SERVER_LOG_CHARACTERS = 8000;

    public int $tries = 1;

    // The Pod gets up to 10 minutes to fetch the repository, then 15 to start the site. Kept under the queue's retry_after.
    public int $timeout = 1700;

    public bool $failOnTimeout = true;

    public function __construct(
        private readonly Environment $environment,
        private readonly int $actionId,
        private readonly bool $autoSyncFromProduction = true,
    ) {}

    public function handle(SiteProvisioningService $provisioner, ActionRecorder $recorder): void
    {
        $env = $this->environment->fresh();
        $site = $env->site;
        $action = Action::find($this->actionId);

        if ($action instanceof Action && ! $action->isRunning()) {
            return;
        }

        try {
            $action?->update(['status' => 'running', 'started_at' => $action->started_at ?? now()]);
            $action?->startStep('environment', 10, 'Creating the environment. This can take several minutes...');

            // The new environment clones its branch as it starts, so the develop branch has to exist by then.
            if ($env->isDevelopment()) {
                $provisioner->createBranch($site, $env->branch, $site->git_default_branch);
            }

            $ok = $provisioner->createEnvironment($site, $env);
            if (! $ok) {
                $env->refresh();
                if ($action instanceof Action && ! $action->fresh()?->isRunning()) {
                    return;
                }
                $env->update(['status' => 'failed']);
                $this->copyServerLog($action);
                $action?->fail($env->health_message ?: 'Container creation failed. Check Docker runner logs for details.');

                return;
            }

            if ($this->autoSyncFromProduction && $site->productionEnvironment && $site->productionEnvironment->id !== $env->id) {
                $action?->succeed('Environment created. Copying the site into it next.');
                $env->update(['status' => 'syncing', 'health_message' => 'Initial clone from production queued...']);
                SyncEnvironmentJob::dispatch($site->productionEnvironment, $env, $site->user_id, 'full')->onQueue('default');
            } else {
                $env->update(['status' => 'active']);
                EnsureTenantCertificatesJob::dispatch($env->id)->onQueue('default');
                $action?->succeed("Environment {$env->name} ready.");
            }
        } catch (\Throwable $e) {
            Log::error('CreateEnvironmentJob failed', ['env' => $env->slug, 'error' => $e->getMessage()]);
            $env->update(['status' => 'failed']);
            $action?->fail('Provision error: ' . $e->getMessage());
        }
    }

    // A timeout kills the worker before handle() can clean up.
    public function failed(?\Throwable $e): void
    {
        $action = Action::find($this->actionId);
        if (! $action instanceof Action || ! $action->isRunning()) {
            return;
        }

        // A Pod runs one job at a time, so a step nobody waits for any more would hold up every other site on it.
        $podJobs = app(PodJobService::class);
        $this->podJobs($action)
            ->whereNotIn('status', PodJob::FINAL)
            ->get()
            ->each(fn (PodJob $job) => $podJobs->cancel($job));

        $this->copyServerLog($action);
        $message = $e instanceof JobStoppedException
            ? $e->getMessage()
            : 'The server did not finish setting up the environment within ' . intdiv($this->timeout, 60) . ' minutes.';
        $action->fail($message);
        Environment::whereKey($this->environment->id)->where('status', 'provisioning')
            ->update(['status' => 'failed', 'health_message' => $message]);
    }

    /** @return Builder<PodJob> */
    private function podJobs(Action $action): Builder
    {
        return PodJob::where('environment_id', $this->environment->id)
            ->where('created_at', '>=', $action->started_at ?? $action->created_at);
    }

    /** The site's own output, such as a failed composer install, reaches only the Pod job, where nobody setting up a site can see it. */
    private function copyServerLog(?Action $action): void
    {
        $log = $action instanceof Action ? $this->podJobs($action)->latest('id')->value('log') : null;
        if (! $action instanceof Action || ! is_string($log)) {
            return;
        }
        $messages = array_filter(array_map(
            static fn (string $line): mixed => data_get(json_decode($line, true), 'message'),
            explode("\n", $log),
        ), is_string(...));
        if ($messages !== []) {
            $action->appendLog("Server log:\n" . mb_substr(implode("\n", $messages), -self::SERVER_LOG_CHARACTERS));
        }
    }
}
