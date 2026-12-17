<?php

namespace App\Console\Commands;

use App\Enums\PilotTaskState;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Notifications\RunnerRolloutFailedNotification;
use App\Services\RunnerRolloutService;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

class RefreshRunnerContainersCommand extends Command
{
    protected $signature = 'lifna:refresh-runner-containers
        {--site= : Only this site slug}
        {--recreate : Recreate containers still on an older runner image (restarts each site briefly)}
        {--canary= : Recreate this site/env first and stop unless it comes back healthy}
        {--stop-on-failure : Stop at the first environment that fails to recreate or comes back unhealthy}';

    protected $description = 'List or recreate active tenant containers that run an older Drupal runner image';

    /** @var list<string> */
    private array $report = [];

    public function handle(SiteProvisioningService $provisioner, RunnerRolloutService $rollouts): int
    {
        $recreate = (bool) $this->option('recreate');
        if (! $recreate) {
            return $this->check($provisioner, false);
        }

        $lock = $rollouts->lock();
        if (! $lock->get()) {
            $this->warn('Another runner rollout is already in progress.');

            return self::SUCCESS;
        }

        try {
            $result = $this->check($provisioner, true);
        } finally {
            $lock->release();
        }

        $ok = $result === self::SUCCESS;
        $rollouts->recordResult($ok, end($this->report) ?: '', implode("\n", $this->report));
        if (! $ok) {
            Notification::send(User::administrators(), new RunnerRolloutFailedNotification(implode("\n", $this->report)));
        }

        return $result;
    }

    private function check(SiteProvisioningService $provisioner, bool $recreate): int
    {
        $query = Environment::with('site')
            ->where('status', 'active')
            ->whereHas('site', fn ($site) => $site->where('status', 'active'));

        if ($slug = $this->option('site')) {
            $query->whereHas('site', fn ($site) => $site->where('slug', $slug));
        }

        // Test environments go first, so a runner that breaks sites stops on one before any live site restarts.
        $all = $query->orderBy('id')->get();
        $envs = $all->reject(fn (Environment $env): bool => $env->isProduction())
            ->concat($all->filter(fn (Environment $env): bool => $env->isProduction()))
            ->values();
        $stopOnFailure = (bool) $this->option('stop-on-failure');
        $busy = $this->environmentsInPilotRuns();

        if (is_string($canary = $this->option('canary')) && $canary !== '') {
            if (! $recreate) {
                $this->say('error', '--canary only makes sense with --recreate.');

                return self::FAILURE;
            }

            [$siteSlug, $envSlug] = array_pad(explode('/', $canary, 2), 2, 'main');
            $canaryEnv = $envs->first(fn (Environment $env): bool => $env->site instanceof Site && $env->site->slug === $siteSlug && $env->slug === $envSlug);
            if (! $canaryEnv instanceof Environment) {
                $this->say('error', "Canary {$siteSlug}/{$envSlug} is not an active environment.");

                return self::FAILURE;
            }

            [$ok] = $this->refresh($provisioner, $canaryEnv, true);
            if (! $ok) {
                $this->say('error', 'Canary failed; no other environment was touched.');

                return self::FAILURE;
            }

            $envs = $envs->reject(fn (Environment $env): bool => $env->is($canaryEnv))->values();
        }

        $stale = 0;
        $recreated = 0;
        $failed = 0;

        // One environment at a time, so only one tenant is restarting at any moment.
        foreach ($envs as $env) {
            if ($recreate && $busy->contains($env->id)) {
                $this->say('line', "{$this->label($env)}: skipped. A Pilot security run is using it.");

                continue;
            }

            [$ok, $state] = $this->refresh($provisioner, $env, $recreate);
            match ($state) {
                'recreated' => $recreated++,
                'stale' => $stale++,
                default => null,
            };

            if (! $ok) {
                $failed++;
                if ($stopOnFailure) {
                    $this->say('error', 'Stopping at the first failure.');

                    break;
                }
            }
        }

        $this->newLine();
        $this->say('info', "Checked {$envs->count()} environment(s). Recreated: {$recreated}. Still on an older image: {$stale}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Restarting a preview while its Pilot run builds or tests it would fail the run for a reason
     * unrelated to the update; the next preview it builds starts on the new runner anyway.
     *
     * @return Collection<int, int>
     */
    private function environmentsInPilotRuns(): Collection
    {
        $working = array_values(array_filter(PilotTaskState::cases(), fn (PilotTaskState $state): bool => $state->isWorking()));

        return PilotTask::query()
            ->whereNotNull('environment_id')
            ->whereIn('state', array_map(fn (PilotTaskState $state): string => $state->value, $working))
            ->pluck('environment_id')
            ->map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0);
    }

    private function label(Environment $env): string
    {
        return ($env->site->slug ?? "site {$env->site_id}") . "/{$env->slug}";
    }

    private function say(string $level, string $message): void
    {
        $this->report[] = $message;
        $this->{$level}($message);
    }

    /** @return array{0: bool, 1: string} */
    private function refresh(SiteProvisioningService $provisioner, Environment $env, bool $recreate): array
    {
        $label = $this->label($env);
        try {
            $result = $provisioner->refreshRunnerContainer($env, $recreate);
        } catch (Throwable $e) {
            $result = ['success' => false, 'stale' => false, 'recreated' => false, 'output' => $e->getMessage()];
        }

        if (! $result['success']) {
            $this->say('error', "{$label}: {$result['output']}");

            return [false, 'failed'];
        }

        if ($result['recreated']) {
            // A container can start on the new image and still not serve, so a recreate only counts once the site answers.
            try {
                $health = $provisioner->runHealthCheck($env->fresh() ?? $env);
            } catch (Throwable $e) {
                $health = ['success' => false, 'message' => $e->getMessage()];
            }

            if (! $health['success']) {
                $this->say('error', "{$label}: recreated but unhealthy. {$health['message']}");

                return [false, 'recreated'];
            }

            $this->say('info', "{$label}: recreated.");

            return [true, 'recreated'];
        }

        if ($result['skipped'] ?? false) {
            $this->say('line', "{$label}: skipped. {$result['output']}");

            return [true, 'skipped'];
        }

        if ($result['stale']) {
            $this->say('warn', "{$label}: on an older runner image.");

            return [true, 'stale'];
        }

        $this->say('line', "{$label}: current.");

        return [true, 'current'];
    }
}
