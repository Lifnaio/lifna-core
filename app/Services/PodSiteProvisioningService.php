<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Facades\Log;

/**
 * Runs environment operations on the Pod that hosts the environment, through signed Pod jobs.
 * Only the lifecycle and drush are supported so far; everything else stops with
 * ServerExecutionUnavailableException rather than falling back to Core's own Docker.
 */
class PodSiteProvisioningService extends SiteProvisioningService
{
    private const int ENSURE_WAIT_SECONDS = 900;

    public function __construct(
        private readonly PodJobRunner $runner,
        private readonly RealSiteProvisioningService $spec,
        private readonly SiteSettingsGenerator $settings,
    ) {}

    public function provisionSite(Site $site): bool
    {
        return true;
    }

    public function createEnvironment(Site $site, Environment $env): bool
    {
        $refusal = $this->unsupportedSiteReason($site);
        $spec = $this->spec->runtimeSpec($site, $env);
        foreach ($spec['env'] as $key => $value) {
            if ($refusal === null && preg_match('/[\r\n\0]/', $value) === 1) {
                $refusal = "Environment variable {$key} has a multi-line value, which Pods do not support yet.";
            }
        }
        if ($refusal !== null) {
            $env->update(['status' => 'failed', 'health_message' => $refusal]);

            return false;
        }

        $env->update(['health_message' => null]);
        $run = $this->runner->run($this->serverOf($env), 'environment.ensure', $this->runtimeParams($site, $env, $spec + ['wait_seconds' => self::ENSURE_WAIT_SECONDS]), $env, self::ENSURE_WAIT_SECONDS + 300);
        if (! $run['success']) {
            $env->update(['status' => 'failed', 'health_message' => substr((string) $run['error'], 0, 4000)]);
            Log::error('[POD] Environment create failed', ['environment' => $env->id, 'job' => $run['job']->job_id]);

            return false;
        }

        $docroot = $run['result']['docroot'] ?? null;
        $env->update([
            'server_path' => $spec['volume'],
            'url' => $spec['url'],
            'drupal_docroot' => is_string($docroot) ? $docroot : null,
        ]);

        return true;
    }

    /** @return array<mixed> */
    public function resumeEnvironment(Site $site, Environment $env): array
    {
        $container = $this->containerNameFor($env);
        $health = $this->runner->run($this->serverOf($env), 'environment.health', ['container' => $container], $env, 60);
        if ($health['success'] && ($health['result']['exists'] ?? false) !== true) {
            $created = $this->createEnvironment($site, $env);

            return ['success' => $created, 'output' => $created ? "Created {$container}" : (string) $env->fresh()?->health_message, 'exit_code' => $created ? 0 : 1];
        }

        $params = $this->runtimeParams($site, $env, ['container' => $container, 'wait_seconds' => 300]);

        return $this->outcome($this->runner->run($this->serverOf($env), 'environment.start', $params, $env, 600), "Started {$container}");
    }

    /** @return array<mixed> */
    public function pauseEnvironment(Environment $env): array
    {
        $params = ['site' => $this->siteOf($env)->slug, 'container' => $this->containerNameFor($env)];

        return $this->outcome($this->runner->run($this->serverOf($env), 'environment.stop', $params, $env, 120), "Stopped {$params['container']}");
    }

    public function deleteEnvironment(Environment $env): bool
    {
        $spec = $this->spec->runtimeSpec($this->siteOf($env), $env);
        $env->update(['status' => 'deleting', 'server_path' => null, 'drupal_docroot' => null, 'health_ok' => false]);
        $run = $this->runner->run($this->serverOf($env), 'resources.remove', [
            'site' => $this->siteOf($env)->slug,
            'containers' => [$spec['container'], $this->meilisearchContainerNameFor($env)],
            'volumes' => [$spec['volume'], $this->meilisearchVolumeNameFor($env)],
        ], $env, 300);
        if (! $run['success']) {
            Log::error('[POD] Environment delete failed', ['environment' => $env->id, 'error' => $run['error']]);
        }

        return $run['success'];
    }

    /** Removes the site's sidecars from every Pod that hosted one of its environments. */
    public function deleteSite(Site $site): bool
    {
        $serverIds = Environment::withTrashed()->where('site_id', $site->id)->whereNotNull('server_id')->distinct()->pluck('server_id');
        $ok = true;
        foreach (Server::whereIn('id', $serverIds)->get() as $server) {
            if ($server->isLocal()) {
                continue;
            }
            if ($server->isRevoked()) {
                continue;
            }
            $run = $this->runner->run($server, 'resources.remove', [
                'site' => $site->slug,
                'containers' => ['lifna-' . $site->slug . '-redis'],
                'volumes' => [],
            ], null, 300);
            $ok = $ok && $run['success'];
        }

        return $ok;
    }

    public function secureRedisSidecar(Site $site): array
    {
        return ['success' => true, 'output' => 'Pods start Redis with a password whenever they create or start an environment.', 'exit_code' => 0];
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    public function runDrushCommand(Environment $env, string $command): array
    {
        $run = $this->runner->run($this->serverOf($env), 'environment.drush', [
            'site' => $this->siteOf($env)->slug,
            'container' => $this->containerNameFor($env),
            'command' => $command,
        ], $env, 300, idempotent: false);
        if (! $run['success']) {
            return ['success' => false, 'output' => (string) $run['error'], 'exit_code' => 1];
        }
        $exit = $run['result']['exit_code'] ?? null;
        $exit = is_int($exit) ? $exit : 1;
        $output = $run['result']['output'] ?? null;

        return ['success' => $exit === 0, 'output' => is_string($output) ? $output : '', 'exit_code' => $exit];
    }

    /** @return array<mixed> */
    public function runHealthCheck(Environment $env): array
    {
        $run = $this->runner->run($this->serverOf($env), 'environment.health', ['container' => $this->containerNameFor($env), 'http' => true], $env, 60);
        $httpStatus = $run['result']['http_status'] ?? null;
        $httpStatus = is_int($httpStatus) ? $httpStatus : 0;
        $httpOk = $run['success'] && $httpStatus >= 200 && $httpStatus < 400;
        $drush = $httpOk ? $this->runDrushCommand($env, 'status --field=bootstrap') : ['success' => false, 'output' => ''];
        $drushOk = $drush['success'] && stripos($drush['output'], 'Successful') !== false;

        $message = match (true) {
            ! $run['success'] => 'Health check failed: ' . $run['error'],
            ! $httpOk => "Health check failed (HTTP {$httpStatus}).",
            $drushOk => "Health checks passed (HTTP {$httpStatus}, Drupal bootstrap ok).",
            default => "Web server responding (HTTP {$httpStatus}). Drupal not yet installed — complete the installer in your browser.",
        };

        return ['success' => $httpOk, 'http_status' => $httpStatus, 'drush_status' => $drushOk, 'message' => $message];
    }

    /** @return array<mixed> */
    public function availableDrupalUpdates(Site $site, string $policy): array
    {
        return [];
    }

    public function browserInstallPending(Environment $env): bool
    {
        return false;
    }

    public function clearInstallPendingMarker(Environment $env): void {}

    public function runtimePhpVersion(Environment $env): ?string
    {
        return null;
    }

    /** @return array<mixed> */
    public function fetchGitLog(Site $site, string $branch): array
    {
        return [];
    }

    /** @return array<mixed> */
    public function listBranches(Environment $env): array
    {
        return [];
    }

    /** @return array<mixed> */
    public function runComposerInstall(Environment $env): array
    {
        throw $this->unavailable('Composer install');
    }

    /** @return array<mixed> */
    public function prepareRuntimeConfig(Environment $env): array
    {
        throw $this->unavailable('Runtime config');
    }

    public function repairRuntimeConfig(Environment $env): array
    {
        throw $this->unavailable('Runtime repair');
    }

    public function runBuildCommand(Environment $env, string $command): array
    {
        throw $this->unavailable('Build commands');
    }

    public function runDeployCommand(Environment $env, string $command): array
    {
        throw $this->unavailable('Deploy commands');
    }

    public function syncWorkers(Environment $env, bool $restart = false): array
    {
        if ($env->workers()->where('enabled', true)->where('type', '!=', 'schedule')->doesntExist()) {
            return ['success' => true, 'output' => 'No workers to run.', 'exit_code' => 0];
        }

        throw $this->unavailable('Running workers');
    }

    public function removeWorkers(Environment $env): array
    {
        return ['success' => true, 'output' => 'Pods do not run workers yet.', 'exit_code' => 0];
    }

    public function workerStatuses(Environment $env): array
    {
        return [];
    }

    public function updateComposerConstraints(Environment $env, array $packageVersions): array
    {
        throw $this->unavailable('Composer updates');
    }

    /**
     * @param  array<mixed>  $packages
     * @return array<mixed>
     */
    public function runComposerUpdate(Environment $env, array $packages): array
    {
        throw $this->unavailable('Composer updates');
    }

    public function runComposerAudit(Environment $env): array
    {
        throw $this->unavailable('Composer audit');
    }

    public function restartBrowserInstall(Environment $env): array
    {
        throw $this->unavailable('Restarting the installer');
    }

    public function createBranch(Site $site, string $branch, string $from = 'main'): bool
    {
        throw $this->unavailable('Git');
    }

    public function mergeBranch(Site $site, string $from, string $into): bool
    {
        throw $this->unavailable('Git');
    }

    /**
     * @param  array<mixed>  $args
     * @return array<mixed>
     */
    public function runGitCommand(Environment $env, array $args): array
    {
        throw $this->unavailable('Git');
    }

    /** @return array<mixed> */
    public function dumpDatabase(Environment $env, string $outputPath): array
    {
        throw $this->unavailable('Backups');
    }

    public function resolveSqliteDatabasePath(Environment $env): array
    {
        throw $this->unavailable('Backups');
    }

    /** @return array<mixed> */
    public function dumpFiles(Environment $env, string $outputPath): array
    {
        throw $this->unavailable('Backups');
    }

    /** @return array<mixed> */
    public function restoreDatabase(Environment $env, string $inputPath): array
    {
        throw $this->unavailable('Restores');
    }

    /** @return array<mixed> */
    public function restoreFiles(Environment $env, string $inputPath): array
    {
        throw $this->unavailable('Restores');
    }

    /** @return array<mixed> */
    public function runSqlOnDrupalDb(Environment $env, string $sql): array
    {
        throw $this->unavailable('Database commands');
    }

    /** @return array<mixed> */
    public function dumpCodebase(Environment $env, string $outputPath): array
    {
        throw $this->unavailable('Exports');
    }

    public function streamExportComponent(Environment $env, string $type, callable $consumer): array
    {
        throw $this->unavailable('Exports');
    }

    /** @return array<mixed> */
    public function activateRelease(Environment $env, string $archivePath): array
    {
        throw $this->unavailable('Release deploys');
    }

    /** @return array<mixed> */
    public function syncCodebase(Environment $source, Environment $target): array
    {
        throw $this->unavailable('Codebase sync');
    }

    public function scrubGitCredentials(Environment $env, bool $recreate = false): array
    {
        throw $this->unavailable('Git credential scrubbing');
    }

    public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
    {
        // The Pod builds and runs its own runner image, so Core's rebuild says nothing about it.
        return ['success' => true, 'stale' => false, 'recreated' => false, 'skipped' => true, 'output' => 'Runs on a Pod.'];
    }

    public function unsupportedSiteReason(Site $site): ?string
    {
        if (filled($site->git_remote_url)) {
            return 'Sites deployed from git cannot run on a Pod yet.';
        }
        if ($site->usesMariadb()) {
            return 'Sites using MariaDB cannot run on a Pod yet.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function runtimeParams(Site $site, Environment $env, array $fields): array
    {
        return array_merge($fields, [
            'site' => $site->slug,
            // Per-site network: customers sharing a Pod can't reach each other's containers.
            'network' => 'lifna-' . $site->slug . '-net',
            'settings_php' => $this->settings->generate($env),
            'redis' => $site->redis_enabled ? [
                'container' => 'lifna-' . $site->slug . '-redis',
                'image' => config()->string('lifna.redis.image'),
                'password' => $site->ensureRedisPassword(),
            ] : null,
            // Sent when off too, so the Pod removes the environment's Meilisearch and its index.
            'meilisearch' => array_merge([
                'enabled' => (bool) $site->meilisearch_enabled,
                'container' => $this->meilisearchContainerNameFor($env),
                'volume' => $this->meilisearchVolumeNameFor($env),
            ], $site->meilisearch_enabled ? [
                'image' => config()->string('lifna.meilisearch.image'),
                'memory' => config()->string('lifna.meilisearch.memory'),
                'env' => $this->spec->meilisearchEnv($env),
            ] : []),
            'routing' => filled(config('lifna.pod.acme_email')) ? [
                'image' => config()->string('lifna.pod.router_image'),
                'acme_email' => config()->string('lifna.pod.acme_email'),
            ] : null,
        ]);
    }

    /**
     * @param  array{success: bool, result: array<string, mixed>, error: string|null}  $run
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function outcome(array $run, string $success): array
    {
        return $run['success']
            ? ['success' => true, 'output' => $success, 'exit_code' => 0]
            : ['success' => false, 'output' => (string) $run['error'], 'exit_code' => 1];
    }

    private function siteOf(Environment $env): Site
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            throw new \LogicException("Environment {$env->id} has no site.");
        }

        return $site;
    }

    private function serverOf(Environment $env): Server
    {
        $server = $env->server;
        if (! $server instanceof Server || $server->isLocal()) {
            throw new \LogicException("Environment {$env->id} is not hosted on a Pod.");
        }

        return $server;
    }

    private function unavailable(string $what): ServerExecutionUnavailableException
    {
        return new ServerExecutionUnavailableException("{$what} is not available for environments on Pods yet.");
    }
}
