<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Facades\Log;

/**
 * Sends each operation to the provisioner for the server that hosts the environment:
 * Core's own Docker for local environments, signed Pod jobs for Pod-hosted ones.
 */
class RoutingSiteProvisioningService extends SiteProvisioningService
{
    public function __construct(
        private readonly SiteProvisioningService $local,
        private readonly ExecutionTargetResolver $resolver,
        private readonly PodSiteProvisioningService $pod,
        private readonly PodPlacementService $placement,
    ) {}

    /** Core's own provisioner, wrapped so Pod-hosted environments go to their Pod when the protocol is on. */
    public static function wrap(SiteProvisioningService $local): SiteProvisioningService
    {
        if (! config('lifna.pod.enabled')) {
            return $local;
        }

        return new self(
            $local,
            new ExecutionTargetResolver($local, fn (): PodSiteProvisioningService => app(PodSiteProvisioningService::class)),
            app(PodSiteProvisioningService::class),
            app(PodPlacementService::class),
        );
    }

    public function provisionSite(Site $site): bool
    {
        // A Core without Docker (Laravel Cloud) has no local network to prepare; its environments go to Pods.
        if (! LocalDocker::enabled()) {
            return true;
        }

        return $this->local->provisionSite($site);
    }

    public function createEnvironment(Site $site, Environment $env): bool
    {
        // Only a brand-new environment is placed; one that already has a container stays where its data is.
        if ($env->server_id === null && blank($env->server_path)) {
            $server = $this->placement->choose($env);
            if ($server instanceof Server) {
                $env->update(['server_id' => $server->id]);
                $env->setRelation('server', $server);
            }
        }

        return $this->resolver->for($env)->createEnvironment($site, $env);
    }

    /** @return array<mixed> */
    public function resumeEnvironment(Site $site, Environment $env): array
    {
        return $this->resolver->for($env)->resumeEnvironment($site, $env);
    }

    /** @return array<mixed> */
    public function pauseEnvironment(Environment $env): array
    {
        return $this->resolver->for($env)->pauseEnvironment($env);
    }

    public function deleteEnvironment(Environment $env): bool
    {
        return $this->resolver->for($env)->deleteEnvironment($env);
    }

    public function deleteSite(Site $site): bool
    {
        $podHosted = Environment::withTrashed()->where('site_id', $site->id)->whereNotNull('server_id')->get()
            ->filter(fn (Environment $env): bool => ! $this->resolver->serverFor($env)->isLocal());
        $removed = true;
        foreach ($podHosted as $env) {
            if ($this->resolver->serverFor($env)->isRevoked()) {
                continue;
            }
            try {
                $removed = $this->resolver->for($env)->deleteEnvironment($env) && $removed;
            } catch (ServerExecutionUnavailableException $e) {
                // The caller decides whether to wait for the Pod; the rest of the site is still removed.
                $removed = false;
                Log::warning('[POD] Could not remove environment from its Pod', ['environment' => $env->id, 'error' => $e->getMessage()]);
            }
        }
        if ($podHosted->isNotEmpty()) {
            $removed = $this->pod->deleteSite($site) && $removed;
        }
        // Without Docker there is nothing of the site's here, and asking for it would fail a deletion whose Pod data has already gone.
        if (! LocalDocker::enabled()) {
            return $removed;
        }

        return $this->local->deleteSite($site) && $removed;
    }

    public function secureRedisSidecar(Site $site): array
    {
        return $this->local->secureRedisSidecar($site);
    }

    /** @return array<mixed> */
    public function runDrushCommand(Environment $env, string $command): array
    {
        return $this->resolver->for($env)->runDrushCommand($env, $command);
    }

    /** @return array<mixed> */
    public function runComposerInstall(Environment $env): array
    {
        return $this->resolver->for($env)->runComposerInstall($env);
    }

    public function runtimePhpVersion(Environment $env): ?string
    {
        return $this->resolver->for($env)->runtimePhpVersion($env);
    }

    /** @return array<mixed> */
    public function prepareRuntimeConfig(Environment $env): array
    {
        return $this->resolver->for($env)->prepareRuntimeConfig($env);
    }

    public function repairRuntimeConfig(Environment $env): array
    {
        return $this->resolver->for($env)->repairRuntimeConfig($env);
    }

    public function runBuildCommand(Environment $env, string $command): array
    {
        return $this->resolver->for($env)->runBuildCommand($env, $command);
    }

    public function runDeployCommand(Environment $env, string $command): array
    {
        return $this->resolver->for($env)->runDeployCommand($env, $command);
    }

    public function runUsageCommand(Environment $env, array $argv): array
    {
        return $this->resolver->for($env)->runUsageCommand($env, $argv);
    }

    public function syncWorkers(Environment $env, bool $restart = false): array
    {
        return $this->resolver->for($env)->syncWorkers($env, $restart);
    }

    public function removeWorkers(Environment $env): array
    {
        return $this->resolver->for($env)->removeWorkers($env);
    }

    public function workerStatuses(Environment $env): array
    {
        return $this->resolver->for($env)->workerStatuses($env);
    }

    public function supportsWorkers(Environment $env): bool
    {
        // Asked on every view of the Workers page, so it must answer for a server that is offline too.
        return ($this->resolver->serverFor($env)->isLocal() ? $this->local : $this->pod)->supportsWorkers($env);
    }

    public function workerLogs(Environment $env, EnvironmentWorker $worker, int $lines = 200): array
    {
        return $this->resolver->for($env)->workerLogs($env, $worker, $lines);
    }

    public function updateComposerConstraints(Environment $env, array $packageVersions): array
    {
        return $this->resolver->for($env)->updateComposerConstraints($env, $packageVersions);
    }

    /**
     * @param  array<mixed>  $packages
     * @return array<mixed>
     */
    public function runComposerUpdate(Environment $env, array $packages): array
    {
        return $this->resolver->for($env)->runComposerUpdate($env, $packages);
    }

    public function runComposerAudit(Environment $env): array
    {
        return $this->resolver->for($env)->runComposerAudit($env);
    }

    public function collectDependencyInventory(Environment $env): array
    {
        return $this->resolver->for($env)->collectDependencyInventory($env);
    }

    /** @return array<mixed> */
    public function runHealthCheck(Environment $env): array
    {
        return $this->resolver->for($env)->runHealthCheck($env);
    }

    /** @return array<mixed> */
    public function availableDrupalUpdates(Site $site, string $policy): array
    {
        return $this->forSite($site)->availableDrupalUpdates($site, $policy);
    }

    public function browserInstallPending(Environment $env): bool
    {
        return $this->resolver->for($env)->browserInstallPending($env);
    }

    public function clearInstallPendingMarker(Environment $env): void
    {
        $this->resolver->for($env)->clearInstallPendingMarker($env);
    }

    public function restartBrowserInstall(Environment $env): array
    {
        return $this->resolver->for($env)->restartBrowserInstall($env);
    }

    /** @return array<mixed> */
    public function fetchGitLog(Site $site, string $branch): array
    {
        return $this->forSite($site)->fetchGitLog($site, $branch);
    }

    public function createBranch(Site $site, string $branch, string $from = 'main'): bool
    {
        return $this->forSite($site)->createBranch($site, $branch, $from);
    }

    public function mergeBranch(Site $site, string $from, string $into): bool
    {
        return $this->forSite($site)->mergeBranch($site, $from, $into);
    }

    /**
     * @param  array<mixed>  $args
     * @return array<mixed>
     */
    public function runGitCommand(Environment $env, array $args): array
    {
        return $this->resolver->for($env)->runGitCommand($env, $args);
    }

    /** @return array<mixed> */
    public function dumpDatabase(Environment $env, string $outputPath): array
    {
        return $this->resolver->for($env)->dumpDatabase($env, $outputPath);
    }

    public function resolveSqliteDatabasePath(Environment $env): array
    {
        return $this->resolver->for($env)->resolveSqliteDatabasePath($env);
    }

    /** @return array<mixed> */
    public function dumpFiles(Environment $env, string $outputPath): array
    {
        return $this->resolver->for($env)->dumpFiles($env, $outputPath);
    }

    /** @return array<mixed> */
    public function restoreDatabase(Environment $env, string $inputPath): array
    {
        return $this->resolver->for($env)->restoreDatabase($env, $inputPath);
    }

    /** @return array<mixed> */
    public function restoreFiles(Environment $env, string $inputPath): array
    {
        return $this->resolver->for($env)->restoreFiles($env, $inputPath);
    }

    /** @return array<mixed> */
    public function runSqlOnDrupalDb(Environment $env, string $sql): array
    {
        return $this->resolver->for($env)->runSqlOnDrupalDb($env, $sql);
    }

    /** @return array<mixed> */
    public function dumpCodebase(Environment $env, string $outputPath): array
    {
        return $this->resolver->for($env)->dumpCodebase($env, $outputPath);
    }

    public function streamExportComponent(Environment $env, string $type, callable $consumer): array
    {
        return $this->resolver->for($env)->streamExportComponent($env, $type, $consumer);
    }

    #[\Override]
    public function streamExportComponents(Environment $env, array $consumers, ?array $scrubRules = null): array
    {
        return $this->resolver->for($env)->streamExportComponents($env, $consumers, $scrubRules);
    }

    /** @return array<mixed> */
    public function listBranches(Environment $env): array
    {
        return $this->resolver->for($env)->listBranches($env);
    }

    /** @return array<mixed> */
    public function activateRelease(Environment $env, string $archivePath): array
    {
        return $this->resolver->for($env)->activateRelease($env, $archivePath);
    }

    /** @return array<mixed> */
    public function syncCodebase(Environment $source, Environment $target): array
    {
        return $this->forPair($source, $target)->syncCodebase($source, $target);
    }

    public function scrubGitCredentials(Environment $env, bool $recreate = false): array
    {
        return $this->resolver->for($env)->scrubGitCredentials($env, $recreate);
    }

    public function connectRepository(Environment $env): array
    {
        return $this->resolver->for($env)->connectRepository($env);
    }

    public function finishRepositoryConnection(Environment $env, bool $rollBack): array
    {
        return $this->resolver->for($env)->finishRepositoryConnection($env, $rollBack);
    }

    public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
    {
        return $this->resolver->for($env)->refreshRunnerContainer($env, $recreate);
    }

    #[\Override]
    public function containerNameFor(Environment $env): string
    {
        return $this->local->containerNameFor($env);
    }

    // Site-wide reads act on the production environment, so they follow wherever it runs.
    private function forSite(Site $site): SiteProvisioningService
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();

        return $env instanceof Environment ? $this->resolver->for($env) : $this->local;
    }

    private function forPair(Environment $source, Environment $target): SiteProvisioningService
    {
        $targetProvisioner = $this->resolver->for($target);
        if ($targetProvisioner instanceof PodSiteProvisioningService && $this->resolver->for($source) instanceof PodSiteProvisioningService) {
            return $targetProvisioner;
        }
        if ($this->resolver->serverFor($source)->id !== $this->resolver->serverFor($target)->id) {
            throw new ServerExecutionUnavailableException('Copying a codebase between servers is not available yet.');
        }

        return $this->resolver->for($target);
    }
}
