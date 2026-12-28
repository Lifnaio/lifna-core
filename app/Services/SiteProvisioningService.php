<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;

/**
 * Interface for site provisioning — real vs mock implementations.
 * Replace MockSiteProvisioningService with RealSiteProvisioningService on Hetzner.
 */
abstract class SiteProvisioningService
{
    public const RABBITMQ_USER = 'lifna';

    abstract public function provisionSite(Site $site): bool;

    abstract public function createEnvironment(Site $site, Environment $env): bool;

    abstract public function resumeEnvironment(Site $site, Environment $env): array;

    abstract public function pauseEnvironment(Environment $env): array;

    abstract public function deleteEnvironment(Environment $env): bool;

    abstract public function deleteSite(Site $site): bool;

    /** @return array{success: bool, output: string, exit_code: int} */
    abstract public function secureRedisSidecar(Site $site): array;

    abstract public function runDrushCommand(Environment $env, string $command): array;

    abstract public function runComposerInstall(Environment $env): array;

    abstract public function runtimePhpVersion(Environment $env): ?string;

    abstract public function prepareRuntimeConfig(Environment $env): array;

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    abstract public function repairRuntimeConfig(Environment $env): array;

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    abstract public function runBuildCommand(Environment $env, string $command): array;

    /**
     * Runs one of the environment's deploy commands in its own container, before it goes live.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    abstract public function runDeployCommand(Environment $env, string $command): array;

    /**
     * Runs a short read-only command in the environment's own container, for usage measurement.
     *
     * @param  list<string>  $argv
     * @return array{success: bool, output: string, exit_code: int}
     */
    abstract public function runUsageCommand(Environment $env, array $argv): array;

    /**
     * Brings the environment's continuous workers in line with its enabled queue and custom
     * workers: starts missing ones, replaces changed ones and removes the rest. $restart
     * replaces every worker, so long-running processes pick up newly deployed code.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    abstract public function syncWorkers(Environment $env, bool $restart = false): array;

    /** @return array{success: bool, output: string, exit_code: int} */
    abstract public function removeWorkers(Environment $env): array;

    /**
     * Container state of each running worker process, keyed by worker id then process number.
     *
     * @return array<int, array<int, string>>
     */
    abstract public function workerStatuses(Environment $env): array;

    /** Whether this environment's server can run continuous workers at all. */
    abstract public function supportsWorkers(Environment $env): bool;

    /**
     * The last lines each process of a continuous worker printed, newest last.
     *
     * @return array{success: bool, output: string}
     */
    abstract public function workerLogs(Environment $env, EnvironmentWorker $worker, int $lines = 200): array;

    /**
     * @param  array<string, string>  $packageVersions
     * @return array{success: bool, output: string, exit_code: int}
     */
    abstract public function updateComposerConstraints(Environment $env, array $packageVersions): array;

    abstract public function runComposerUpdate(Environment $env, array $packages): array;

    /**
     * Output is Composer's raw stdout so the JSON report stays parseable.
     *
     * @return array{success: bool, output: string, exit_code: int, error_output: string}
     */
    abstract public function runComposerAudit(Environment $env): array;

    /**
     * Runs resources/scripts/dependency-inventory.php in the environment's container: runtime
     * versions plus the site's JavaScript lockfiles, as JSON on stdout.
     *
     * @return array{success: bool, output: string, exit_code: int, error_output: string}
     */
    abstract public function collectDependencyInventory(Environment $env): array;

    protected function dependencyInventoryScript(): string
    {
        $script = (string) file_get_contents(resource_path('scripts/dependency-inventory.php'));

        return (string) preg_replace('/^<\?php\s*/', '', $script);
    }

    abstract public function runHealthCheck(Environment $env): array;

    abstract public function availableDrupalUpdates(Site $site, string $policy): array;

    abstract public function browserInstallPending(Environment $env): bool;

    abstract public function clearInstallPendingMarker(Environment $env): void;

    /**
     * Empty the database of a site whose browser install never finished, so
     * the installer can start again from its first screen.
     *
     * @return array{success: bool, message: string}
     */
    abstract public function restartBrowserInstall(Environment $env): array;

    abstract public function fetchGitLog(Site $site, string $branch): array;

    abstract public function createBranch(Site $site, string $branch, string $from = 'main'): bool;

    abstract public function mergeBranch(Site $site, string $from, string $into): bool;

    abstract public function runGitCommand(Environment $env, array $args): array;

    /** Stream a gzipped SQL dump to $outputPath. Returns success/failure. */
    abstract public function dumpDatabase(Environment $env, string $outputPath): array;

    /**
     * Locate and verify the active SQLite database file in an environment.
     *
     * @return array{success: bool, path?: string, output: string, exit_code: int}
     */
    abstract public function resolveSqliteDatabasePath(Environment $env): array;

    /** Stream a tar.gz of the public files directory to $outputPath. */
    abstract public function dumpFiles(Environment $env, string $outputPath): array;

    /** Restore a gzipped SQL dump into the env's database. */
    abstract public function restoreDatabase(Environment $env, string $inputPath): array;

    /** Restore a tar.gz of the public files directory into the env's volume. */
    abstract public function restoreFiles(Environment $env, string $inputPath): array;

    /** Pipe SQL into the env's Drupal database via `drush sql:cli`. */
    abstract public function runSqlOnDrupalDb(Environment $env, string $sql): array;

    /**
     * Identifier the broker uses to address this env's runtime (Docker container name
     * in production, an opaque label in mock). Exposed publicly because the shell broker
     * must address the same target Laravel addresses.
     */
    public function containerNameFor(Environment $env): string
    {
        return 'lifna-' . $env->site->slug . '-' . $env->slug;
    }

    public function meilisearchContainerNameFor(Environment $env): string
    {
        return $this->containerNameFor($env) . '-meilisearch';
    }

    /** Includes sites.id, like the code volumes, so a recreated same-slug site never inherits an index. */
    public function meilisearchVolumeNameFor(Environment $env): string
    {
        return $this->containerNameFor($env) . '-' . $env->site_id . '-meilisearch-data';
    }

    public function meilisearchUrlFor(Environment $env): string
    {
        return 'http://' . $this->meilisearchContainerNameFor($env) . ':7700';
    }

    public function rabbitmqUrlFor(Environment $env): string
    {
        return 'amqp://' . self::RABBITMQ_USER . ':' . $env->ensureRabbitmqPassword() . '@' . $this->rabbitmqContainerNameFor($env) . ':5672/%2F';
    }

    public function rabbitmqContainerNameFor(Environment $env): string
    {
        return $this->containerNameFor($env) . '-rabbitmq';
    }

    /** Includes sites.id, like the code volumes, so a recreated same-slug site never inherits messages. */
    public function rabbitmqVolumeNameFor(Environment $env): string
    {
        return $this->containerNameFor($env) . '-' . $env->site_id . '-rabbitmq-data';
    }

    /** Stream a tar.gz of the codebase (excluding generated DB/files state) to $outputPath. */
    abstract public function dumpCodebase(Environment $env, string $outputPath): array;

    /** @return array{success: bool, output: string, exit_code: int} */
    abstract public function streamExportComponent(Environment $env, string $type, callable $consumer): array;

    /**
     * Streams several components, each to its own consumer. 'component' names the one that failed, when that is known.
     *
     * @param  array<string, callable(string): mixed>  $consumers  by component
     * @param  ?list<array{name: string, sql: string}>  $scrubRules  removes personal data from the database first; only Pods can
     * @return array{success: bool, output: string, exit_code: int, component?: string}
     */
    public function streamExportComponents(Environment $env, array $consumers, ?array $scrubRules = null): array
    {
        if ($scrubRules !== null) {
            throw new \RuntimeException('Personal data can only be removed from exports of sites on Pods.');
        }
        foreach ($consumers as $type => $consumer) {
            $result = $this->streamExportComponent($env, $type, $consumer);
            if (! $result['success']) {
                return [...$result, 'component' => $type];
            }
        }

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    /** List remote git branches available in the env's repo. Returns array of branch names. */
    abstract public function listBranches(Environment $env): array;

    /**
     * Replace the env's code with an already-verified release archive, keeping its
     * uploaded files, local settings, data directories and any legacy .git checkout.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    abstract public function activateRelease(Environment $env, string $archivePath): array;

    /** Copy composer.json/composer.lock from source to target, then composer install. */
    abstract public function syncCodebase(Environment $source, Environment $target): array;

    /**
     * Strip git credentials left in an env's checkout and container by older
     * imports. Returns which traces were found and whether the container was recreated.
     *
     * @return array{success: bool, token_in_container_env: bool, recreated: bool, output: string}
     */
    abstract public function scrubGitCredentials(Environment $env, bool $recreate = false): array;

    /**
     * Makes an environment whose code never came from git track the site's
     * newly connected remote. The current code is committed locally first and
     * nothing is pushed; `branches` lists the branches the remote already has.
     *
     * @return array{success: bool, output: string, branches: list<string>}
     */
    abstract public function connectRepository(Environment $env): array;

    /**
     * After connectRepository(): keeps the connection, or with $rollBack puts the checkout's
     * .git and .gitignore back exactly as they were before it.
     *
     * @return array{success: bool, output: string}
     */
    abstract public function finishRepositoryConnection(Environment $env, bool $rollBack): array;

    /**
     * Compare an env's running container with the current runner image tag. A
     * rebuilt image only reaches a tenant once its container is recreated.
     *
     * @return array{success: bool, stale: bool, recreated: bool, skipped?: bool, output: string}
     */
    abstract public function refreshRunnerContainer(Environment $env, bool $recreate = false): array;

    protected function sanitiseLogOutput(string $output): string
    {
        // Redact common secret patterns to ensure no credentials in logs
        $patterns = [
            '/DB_PASSWORD=\S+/' => 'DB_PASSWORD=[REDACTED]',
            '/STRIPE_SECRET=\S+/' => 'STRIPE_SECRET=[REDACTED]',
            '/password["\s:=]+\S+/i' => 'password=[REDACTED]',
            '/token["\s:=]+\S+/i' => 'token=[REDACTED]',
            '/secret["\s:=]+\S+/i' => 'secret=[REDACTED]',
            '/-----BEGIN[^-]+-----.*?-----END[^-]+-----/s' => '[CERTIFICATE REDACTED]',
        ];
        foreach ($patterns as $pattern => $replacement) {
            $output = preg_replace($pattern, $replacement, (string) $output);
        }

        return $output;
    }
}
