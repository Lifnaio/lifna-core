<?php

namespace App\Console\Commands;

use App\Enums\PilotTaskState;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Notifications\RunnerRolloutFailedNotification;
use App\Services\RealSiteProvisioningService;
use App\Services\RunnerImageResolver;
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
        {--recreate : Move environments still on an older runner onto the current one (each site restarts briefly)}
        {--canary= : Update this site/env first and stop unless it comes back healthy}
        {--minimum-php= : Patched PHP releases the new runners must have, e.g. "8.3.31 8.4.20"}
        {--continue-on-failure : Keep going after an environment fails its update or is rolled back}
        {--stop-on-failure : Kept for older schedules; stopping at the first failure is now the default}';

    protected $description = 'List or update active tenant containers that run an older Drupal runner image';

    /** Outcomes after which nobody knows the environment is serving, so nothing else may be touched. */
    private const array UNSAFE = ['rollback_failed', 'recovery_pending'];

    /** @var list<string> */
    private array $report = [];

    /** @var array{checked: int, updated: int, current: int, stale: int, failed: int, rolled_back: int, skipped: int} */
    private array $counts = ['checked' => 0, 'updated' => 0, 'current' => 0, 'stale' => 0, 'failed' => 0, 'rolled_back' => 0, 'skipped' => 0];

    public function handle(SiteProvisioningService $provisioner, RunnerRolloutService $rollouts, RunnerImageResolver $images): int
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
            $result = $this->freezeTargets($images) ? $this->check($provisioner, true) : self::FAILURE;
        } finally {
            $images->unfreeze();
            $lock->release();
        }

        $ok = $result === self::SUCCESS;
        $rollouts->recordResult($ok, end($this->report) ?: '', implode("\n", $this->report));
        if (! $ok) {
            Notification::send(User::administrators(), new RunnerRolloutFailedNotification(implode("\n", $this->report)));
        }

        return $result;
    }

    /**
     * Pins every runner a Pod environment in scope uses to one digest before the first update,
     * so a tag that moves mid-rollout can't put environments on different builds. A tag whose
     * digest can't be established stops the rollout before anything is touched.
     */
    private function freezeTargets(RunnerImageResolver $images): bool
    {
        $minimum = (string) ($this->option('minimum-php') ?? '');
        if ($minimum !== '') {
            $parsed = RunnerImageResolver::parseMinimumPhp($minimum);
            if ($parsed === []) {
                $this->say('error', "--minimum-php needs versions like 8.3.31, not \"{$minimum}\".");

                return false;
            }
            $images->requireMinimumPhp($parsed);
        }

        $spec = app(RealSiteProvisioningService::class);
        $targets = $this->environments()
            ->filter(fn (Environment $env): bool => $env->server instanceof Server && ! $env->server->isLocal())
            ->map(fn (Environment $env): string => $spec->runnerImageFor($env))
            ->unique()->values()->all();
        if ($targets === []) {
            return true;
        }

        $frozen = $images->freeze(array_values($targets));
        foreach ($frozen['pinned'] as $tag => $pinned) {
            $this->say('line', "Target for {$tag}: {$pinned}");
        }
        foreach ($frozen['failed'] as $tag => $why) {
            $this->say('error', "No trusted digest for {$tag} ({$why}); no environment was touched.");
        }

        return $frozen['failed'] === [];
    }

    /** @return Collection<int, Environment> */
    private function environments(): Collection
    {
        $query = Environment::with(['site', 'server'])
            ->where('status', 'active')
            ->whereHas('site', fn ($site) => $site->where('status', 'active'));

        if ($slug = $this->option('site')) {
            $query->whereHas('site', fn ($site) => $site->where('slug', $slug));
        }

        return $query->orderBy('id')->get();
    }

    private function check(SiteProvisioningService $provisioner, bool $recreate): int
    {
        // Test environments go first, so a runner that breaks sites stops on one before any live site restarts.
        $all = $this->environments();
        $envs = $all->reject(fn (Environment $env): bool => $env->isProduction())
            ->concat($all->filter(fn (Environment $env): bool => $env->isProduction()))
            ->values();
        $continue = (bool) $this->option('continue-on-failure');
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

            [$ok] = $this->refresh($provisioner, $canaryEnv, true, canary: true);
            if (! $ok) {
                $this->say('error', 'Canary failed; no other environment was touched.');
                $this->summary();

                return self::FAILURE;
            }

            $envs = $envs->reject(fn (Environment $env): bool => $env->is($canaryEnv))->values();
        }

        // One environment at a time, so only one tenant is restarting at any moment.
        foreach ($envs as $env) {
            if ($recreate && $busy->contains($env->id)) {
                $this->counts['skipped']++;
                $this->say('line', "{$this->label($env)}: skipped. A Pilot security run is using it.");

                continue;
            }

            [$ok, $outcome] = $this->refresh($provisioner, $env, $recreate);
            if ($ok) {
                continue;
            }
            if (in_array($outcome, self::UNSAFE, true)) {
                $this->say('error', 'Stopping: recovery of that environment is incomplete or unknown.');

                break;
            }
            if ($recreate && ! $continue) {
                $this->say('error', 'Stopping at the first failure.');

                break;
            }
        }

        $this->summary();

        return $this->counts['failed'] + $this->counts['rolled_back'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function summary(): void
    {
        $c = $this->counts;
        $this->newLine();
        $this->say('info', "Checked {$c['checked']} environment(s). Updated: {$c['updated']}. Current: {$c['current']}. Still on an older image: {$c['stale']}. Rolled back: {$c['rolled_back']}. Failed: {$c['failed']}. Skipped: {$c['skipped']}.");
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

    /**
     * Providers without explicit outcomes (the local Docker host, the mock) are mapped onto the
     * same names, so every environment is counted and judged the same way.
     *
     * @param  array<string, mixed>  $result
     */
    private function outcomeOf(array $result): string
    {
        if (is_string($result['outcome'] ?? null)) {
            return $result['outcome'];
        }

        return match (true) {
            ($result['skipped'] ?? false) === true => 'skipped',
            ! ($result['success'] ?? false) => 'failed',
            ($result['recreated'] ?? false) === true => 'updated',
            ($result['stale'] ?? false) === true => 'stale',
            default => 'already_current',
        };
    }

    /** @return array{0: bool, 1: string} */
    private function refresh(SiteProvisioningService $provisioner, Environment $env, bool $recreate, bool $canary = false): array
    {
        $label = $this->label($env);
        $this->counts['checked']++;
        try {
            $result = $provisioner->refreshRunnerContainer($env, $recreate);
        } catch (Throwable $e) {
            $result = ['success' => false, 'stale' => false, 'recreated' => false, 'output' => $e->getMessage()];
        }
        $outcome = $this->outcomeOf($result);
        $output = (string) ($result['output'] ?? '');
        $detail = $this->detail($result);

        switch ($outcome) {
            case 'skipped':
                $this->counts['skipped']++;
                $this->say('line', "{$label}: skipped. {$output}");

                return [true, $outcome];
            case 'stale':
                $this->counts['stale']++;
                $this->say('warn', "{$label}: on an older runner image.{$detail}");

                return [true, $outcome];
            case 'rolled_back':
                $this->counts['rolled_back']++;
                $this->counts['stale']++;
                $this->say('error', "{$label}: rolled back, still on the old runner. {$output}{$detail}");

                return [false, $outcome];
            case 'updated':
            case 'already_current':
                break;
            default:
                $this->counts['failed']++;
                if (($result['stale'] ?? false) === true) {
                    $this->counts['stale']++;
                }
                $this->say('error', "{$label}: " . ($outcome === 'failed' ? '' : "{$outcome}. ") . "{$output}{$detail}");

                return [false, $outcome];
        }

        // A canary that was already current proves nothing about the site unless it is healthy,
        // and Core checks every update through its own health check too.
        if ($outcome === 'updated' || $canary) {
            try {
                $health = $provisioner->runHealthCheck($env->fresh() ?? $env);
            } catch (Throwable $e) {
                $health = ['success' => false, 'message' => $e->getMessage()];
            }

            if (! $health['success']) {
                $this->counts['failed']++;
                $this->counts[$outcome === 'updated' ? 'updated' : 'current']++;
                $this->say('error', "{$label}: " . ($outcome === 'updated' ? 'updated' : 'current') . " but unhealthy. {$health['message']}{$detail}");

                return [false, 'unhealthy'];
            }
        }

        if ($outcome === 'updated') {
            $this->counts['updated']++;
            $this->say('info', "{$label}: updated.{$detail}");

            return [true, $outcome];
        }

        $this->counts['current']++;
        $this->say('line', "{$label}: current.");

        return [true, $outcome];
    }

    /** @param  array<string, mixed>  $result */
    private function detail(array $result): string
    {
        $parts = array_filter([
            is_string($result['failed_stage'] ?? null) ? "failed at {$result['failed_stage']}" : null,
            is_string($result['php_version'] ?? null) ? "PHP {$result['php_version']}" : null,
            isset($result['previous_image_id']) && is_string($result['previous_image_id']) ? 'was ' . substr($result['previous_image_id'], 0, 19) : null,
            isset($result['resulting_image_id']) && is_string($result['resulting_image_id']) ? 'now ' . substr($result['resulting_image_id'], 0, 19) : null,
        ]);

        return $parts === [] ? '' : ' (' . implode(', ', $parts) . ')';
    }
}
