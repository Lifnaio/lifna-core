<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteResource;
use App\Services\Infrastructure\PodDns;
use Illuminate\Support\Facades\Log;

/**
 * Runs environment operations on the Pod that hosts the environment, through signed Pod jobs.
 * The lifecycle, git, Composer, SQL and deploy and build commands are supported; everything else stops with
 * ServerExecutionUnavailableException rather than falling back to Core's own Docker.
 */
class PodSiteProvisioningService extends SiteProvisioningService
{
    /**
     * Checks and empties in one command, so an install can't finish in between. The installer names user 1 last,
     * as Core's own hosts check too. Any answer it can't read stops it before the database is touched.
     */
    private const string EMPTY_UNFINISHED_INSTALL = <<<'SH'
        set -e
        tables="$(vendor/bin/drush sql:query "SELECT CONCAT('tables=', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('config', 'users_field_data')")"
        case "$tables" in
            *tables=2*)
                admin="$(vendor/bin/drush sql:query "SELECT CONCAT('admin=[', COALESCE(MAX(name), ''), ']') FROM users_field_data WHERE uid = 1")"
                case "$admin" in
                    *'admin=[]'* | *'admin=[placeholder-for-uid-1]'*) ;;
                    *'admin=['*) echo lifna-installed; exit 0 ;;
                    *) echo "Could not tell whether Drupal is installed." >&2; exit 1 ;;
                esac
                ;;
            *tables=0* | *tables=1*) ;;
            *) echo "Could not read the database." >&2; exit 1 ;;
        esac
        vendor/bin/drush sql:drop -y
        echo lifna-emptied
        SH;

    private const int ENSURE_WAIT_SECONDS = 900;

    public const string CODE_EXPORT_NEEDS_UPDATE = 'The server this environment runs on needs an update before Lifna can export its code. Servers update themselves, so try again later.';

    public const string ENSURE = 'environment.ensure@1';

    public const string GIT_FETCH = 'git.fetch@1';

    public const string DATABASE = 'database.ensure@1';

    public const string EXEC = 'environment.exec@1';

    public const string GIT_PUSH = 'git.push@1';

    public const string REFRESH_RUNNER = 'environment.refresh-runner@1';

    // The same transactional refresh, able to mount a git mirror on the replacement.
    public const string REFRESH_RUNNER_GIT = 'environment.refresh-runner@2';

    // Time budget of one runner refresh on the Pod. The Pod stops the forward path early enough
    // to roll back inside the job's deadline, so Core never gives up while a rollback still runs.
    private const int REFRESH_PREPARE_SECONDS = 900;

    private const int REFRESH_HEALTH_SECONDS = 300;

    private const int REFRESH_ROLLBACK_SECONDS = 600;

    public function __construct(
        private readonly PodJobRunner $runner,
        private readonly RealSiteProvisioningService $spec,
        private readonly SiteSettingsGenerator $settings,
        private readonly TenantGitMirror $mirror,
        private readonly GitHubService $github,
        private readonly PodDns $dns,
        private readonly RunnerImageResolver $images,
        private readonly EnvironmentMemoryService $memory,
    ) {}

    public function provisionSite(Site $site): bool
    {
        return true;
    }

    public function createEnvironment(Site $site, Environment $env): bool
    {
        $server = $this->serverOf($env);
        $refusal = $this->unsupportedSiteReason($site);
        // Every Pod agent has offered environment.ensure, so only the later operations are checked.
        if ($refusal === null && ! $server->hasCapabilities(array_values(array_diff($this->requiredCapabilitiesFor($site), [self::ENSURE])))) {
            $refusal = "Pod {$server->name} needs an agent update to host this site. Re-run the Pod installer, then retry.";
        }
        $spec = $this->podSpec($site, $env);
        foreach ($spec['env'] as $key => $value) {
            if ($refusal === null && preg_match('/[\r\n\0]/', $value) === 1) {
                $refusal = "Environment variable {$key} has a multi-line value, which Pods do not support yet.";
            }
        }
        if ($refusal !== null) {
            return $this->failEnvironment($env, $refusal);
        }

        // Record the Pod's hostname now: the row was created before placement, so it still holds the Core domain.
        $env->update(['health_message' => null, 'url' => $spec['url']]);
        if ($site->usesMariadb()) {
            $run = $this->runner->run($server, 'database.ensure', $this->databaseParams($site, $env), $env, 300);
            if (! $run['success']) {
                return $this->failEnvironment($env, 'Could not start the database: ' . $run['error'], $run);
            }
        }

        $git = null;
        if (filled($site->git_remote_url)) {
            $fetched = $this->fetchIntoMirror($site, $env, $spec);
            if (! is_array($fetched['git'])) {
                return $this->failEnvironment($env, $fetched['error'], $fetched['run']);
            }
            $git = $fetched['git'];
        }

        // The Pod requests the certificate as soon as the environment starts, so the name must resolve to it first.
        $this->dns->point((string) parse_url($spec['url'], PHP_URL_HOST), $server);
        // Sites with a raised cap give memory back before another environment joins them.
        rescue(fn () => $this->memory->sync($server));
        $cap = $this->memory->raisedCapFor($env, $server);
        $params = $this->runtimeParams($site, $env, $spec + ['wait_seconds' => self::ENSURE_WAIT_SECONDS, 'git' => $git]);
        if ($cap !== null) {
            $params['limits'] = ['memory' => "{$cap}m"];
        }
        $run = $this->runner->run($server, 'environment.ensure', $params, $env, self::ENSURE_WAIT_SECONDS + 300);
        if (! $run['success']) {
            return $this->failEnvironment($env, (string) $run['error'], $run);
        }
        $env->update(['memory_cap_mb' => $cap]);

        $docroot = $run['result']['docroot'] ?? null;
        $env->update([
            'server_path' => $spec['volume'],
            'url' => $spec['url'],
            'drupal_docroot' => is_string($docroot) ? $docroot : null,
        ]);

        return true;
    }

    /**
     * Operations a Pod must offer to host the site: git sites need the repository fetched into
     * a mirror, MariaDB sites need the database sidecar.
     *
     * @return list<string>
     */
    public function requiredCapabilities(string $type, string $dbDriver): array
    {
        return array_values(array_filter([
            self::ENSURE,
            $type !== 'new' ? self::GIT_FETCH : null,
            $dbDriver === 'mariadb' ? self::DATABASE : null,
        ]));
    }

    /** @return list<string> */
    public function requiredCapabilitiesFor(Site $site): array
    {
        return $this->requiredCapabilities(filled($site->git_remote_url) ? 'git' : 'new', (string) $site->db_driver);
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
        $env->update(['status' => 'deleting', 'health_ok' => false]);
        $run = $this->runner->run($this->serverOf($env), 'resources.remove', [
            'site' => $this->siteOf($env)->slug,
            'containers' => [$spec['container'], $this->meilisearchContainerNameFor($env), $this->rabbitmqContainerNameFor($env)],
            'volumes' => [$spec['volume'], $this->meilisearchVolumeNameFor($env), $this->rabbitmqVolumeNameFor($env), $this->mirror->volumeFor($spec['volume'])],
        ], $env, 300);
        if (! $run['success']) {
            Log::error('[POD] Environment delete failed', ['environment' => $env->id, 'error' => $run['error']]);
        } else {
            // Only now: server_path names the volume, which another try needs to find it.
            $env->update(['server_path' => null, 'drupal_docroot' => null]);
        }
        $this->dns->remove((string) parse_url($spec['url'], PHP_URL_HOST), $this->serverOf($env));

        return $run['success'];
    }

    /**
     * Removes an environment's containers and volumes from one Pod without touching the
     * environment row, for the copy left behind when it moves to another Pod.
     */
    public function removeEnvironmentFrom(Environment $env, Server $server): bool
    {
        $spec = $this->spec->runtimeSpec($this->siteOf($env), $env);
        $run = $this->runner->run($server, 'resources.remove', [
            'site' => $this->siteOf($env)->slug,
            'containers' => [$spec['container'], $this->meilisearchContainerNameFor($env), $this->rabbitmqContainerNameFor($env)],
            'volumes' => [$spec['volume'], $this->meilisearchVolumeNameFor($env), $this->rabbitmqVolumeNameFor($env), $this->mirror->volumeFor($spec['volume'])],
            // No environment on the job: after a move it is hosted elsewhere, and a Pod refuses jobs for environments it doesn't host.
        ], null, 300);
        if (! $run['success']) {
            Log::error('[POD] Removing environment copy failed', ['environment' => $env->id, 'server' => $server->slug, 'error' => $run['error']]);
        }
        $this->dns->remove((string) parse_url($spec['url'], PHP_URL_HOST), $server);

        return $run['success'];
    }

    /** Removes the site's Redis and MariaDB sidecars, and the database volume, from one Pod. */
    public function removeSiteSidecarsFrom(Site $site, Server $server): bool
    {
        $run = $this->runner->run($server, 'resources.remove', [
            'site' => $site->slug,
            'containers' => ['lifna-' . $site->slug . '-redis', 'lifna-' . $site->slug . '-db'],
            'volumes' => $site->usesMariadb() ? [$this->mariadbVolumeName($site)] : [],
        ], null, 300);
        if ($run['success']) {
            SiteResource::query()->where('site_id', $site->id)->where('server_id', $server->id)->delete();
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
            if (! in_array($server->status, ['active', 'degraded'], true)) {
                $ok = false;

                continue;
            }
            $ok = $this->removeSiteSidecarsFrom($site, $server) && $ok;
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
        // Drush is asked even when HTTP fails, so a site behind an error page or a slow front page still counts as installed.
        $running = $run['success'] && ($run['result']['running'] ?? false) === true;
        $drush = $running ? $this->runDrushCommand($env, 'status --field=bootstrap') : ['success' => false, 'output' => ''];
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
        try {
            $result = $this->exec($env, ['php', '-r', 'echo PHP_VERSION;'], timeout: 30);
        } catch (ServerExecutionUnavailableException) {
            return null;
        }

        return $result['success'] ? trim((string) $result['output']) : null;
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
        return $this->exec($env, ['sh', '-lc', 'rm -rf vendor && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader'], ['COMPOSER_ALLOW_SUPERUSER' => '1'], timeout: 600);
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    public function prepareRuntimeConfig(Environment $env): array
    {
        $env = $env->fresh(['site']) ?? $env;
        $docroot = $this->docrootOf($env);
        $settings = escapeshellarg($docroot . '/sites/default/lifna.settings.php');
        $configSync = escapeshellarg($docroot . '/../config/sync');
        $compiledPhp = escapeshellarg($docroot . '/sites/default/files/php');
        $script = self::UNLOCK_SITES_DEFAULT . "\n"
            . RealSiteProvisioningService::lifnaSettingsIncludeScript($docroot) . "\n"
            . "cat > {$settings} || exit 1\n"
            . "mkdir -p {$configSync}\n"
            . "rm -rf {$compiledPhp} /tmp/drupal* 2>/dev/null || true\n";

        try {
            $result = $this->exec($env, ['sh', '-c', $script], stdin: $this->settings->generate($env), timeout: 60);
        } catch (ServerExecutionUnavailableException $e) {
            // environment.ensure already wrote lifna.settings.php, so the deploy can carry on with it.
            return ['success' => false, 'output' => $e->getMessage(), 'exit_code' => 1];
        }

        return $result['success']
            ? ['success' => true, 'output' => 'Drupal runtime config refreshed.', 'exit_code' => 0]
            : $result;
    }

    // The runner image on a Pod owns its installer scripts, so a repair is the same refresh.
    public function repairRuntimeConfig(Environment $env): array
    {
        return $this->prepareRuntimeConfig($env);
    }

    public function runBuildCommand(Environment $env, string $command): array
    {
        return $this->exec($env, ['sh', '-lc', $command], ['NPM_CONFIG_CACHE' => '/tmp/.npm'], timeout: 900);
    }

    public function runDeployCommand(Environment $env, string $command): array
    {
        return $this->exec($env, ['sh', '-lc', $command], timeout: 900);
    }

    public function runUsageCommand(Environment $env, array $argv): array
    {
        return $this->exec($env, $argv, timeout: 60, rawStdoutOnSuccess: true);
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

    public function supportsWorkers(Environment $env): bool
    {
        return false;
    }

    public function workerLogs(Environment $env, EnvironmentWorker $worker, int $lines = 200): array
    {
        return ['success' => false, 'output' => 'Pods do not run workers yet.'];
    }

    public function updateComposerConstraints(Environment $env, array $packageVersions): array
    {
        $constraints = [];
        foreach ($packageVersions as $package => $version) {
            if ($package !== '' && $version !== '') {
                $constraints[] = "{$package}:{$version}";
            }
        }
        if ($constraints === []) {
            return ['success' => true, 'output' => 'No Composer constraints needed updates.', 'exit_code' => 0];
        }

        return $this->exec($env, ['composer', 'require', ...$constraints, '--no-update', '--no-interaction'], ['COMPOSER_ALLOW_SUPERUSER' => '1'], timeout: 180);
    }

    /**
     * @param  array<mixed>  $packages
     * @return array<mixed>
     */
    public function runComposerUpdate(Environment $env, array $packages): array
    {
        $packages = array_values(array_filter(array_unique(array_map(fn (mixed $package): string => is_scalar($package) ? (string) $package : '', $packages))));
        if ($packages === []) {
            return ['success' => false, 'output' => 'No Composer packages selected for update.', 'exit_code' => 1];
        }

        // Composer 2.9+ refuses to load locked packages with advisories, which makes any targeted security update unresolvable.
        return $this->exec($env, ['composer', 'update', ...$packages, '--with-all-dependencies', '--no-interaction', '--prefer-dist', '--optimize-autoloader'], [
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            'COMPOSER_NO_SECURITY_BLOCKING' => '1',
        ], timeout: 1800);
    }

    public function collectDependencyInventory(Environment $env): array
    {
        $run = $this->execRaw($env, ['php', '-r', $this->dependencyInventoryScript()], [], null, 120);
        if (! $run['ran']) {
            return ['success' => false, 'output' => '', 'exit_code' => 1, 'error_output' => $run['error']];
        }

        return [
            'success' => $run['exit_code'] === 0 && ! $run['stdout_truncated'],
            'output' => $run['stdout'],
            'exit_code' => $run['exit_code'],
            'error_output' => $run['stdout_truncated'] ? 'The lockfiles are larger than a Pod returns in one command.' : $this->sanitiseLogOutput($run['stderr']),
        ];
    }

    public function runComposerAudit(Environment $env): array
    {
        $run = $this->execRaw($env, ['composer', 'audit', '--format=json', '--no-interaction'], [], null, 300);
        if (! $run['ran']) {
            return ['success' => false, 'output' => '', 'exit_code' => 1, 'error_output' => $run['error']];
        }

        // Composer exits 1 to 3 when it finds vulnerable or abandoned packages. Its JSON is returned
        // unredacted: advisory titles mention "password" and "token", which redaction would mangle.
        return [
            'success' => in_array($run['exit_code'], [0, 1, 2, 3], true) && ! $run['stdout_truncated'],
            'output' => $run['stdout'],
            'exit_code' => $run['exit_code'],
            'error_output' => $this->sanitiseLogOutput($run['stderr']),
        ];
    }

    public function restartBrowserInstall(Environment $env): array
    {
        $site = $this->siteOf($env);
        if (! $site->usesMariadb() || ! $env->db_name || ! $env->db_user) {
            return ['success' => false, 'message' => "{$env->name} has no managed database to reset."];
        }
        $installed = ['success' => false, 'message' => "Drupal is already installed on {$env->name}, so its database was left alone."];
        if ($env->drupal_installed_at !== null) {
            return $installed;
        }

        try {
            $run = $this->exec($env, ['sh', '-c', self::EMPTY_UNFINISHED_INSTALL], timeout: 180);
        } catch (ServerExecutionUnavailableException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
        if (! $run['success']) {
            return ['success' => false, 'message' => 'Resetting the database failed: ' . trim($run['output'])];
        }

        return match (true) {
            str_contains($run['output'], 'lifna-installed') => $installed,
            str_contains($run['output'], 'lifna-emptied') => ['success' => true, 'message' => "Emptied the {$env->name} database. Open the installer and run it in one browser tab."],
            default => ['success' => false, 'message' => 'Resetting the database failed: the server gave no clear answer.'],
        };
    }

    // Same steps as Core's own hosts, through the production checkout and its mirror.
    public function createBranch(Site $site, string $branch, string $from = 'main'): bool
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env instanceof Environment) {
            return false;
        }

        $fetch = $this->runGitCommand($env, ['fetch', 'origin']);
        $branchCmd = $this->runGitCommand($env, ['branch', $branch, "origin/{$from}"]);
        // Best effort: a read-only token, or a branch the provider already made, leaves this a no-op.
        $this->runGitCommand($env, ['push', '--set-upstream', 'origin', $branch]);

        return $fetch['success'] && ($branchCmd['success'] || (is_string($branchCmd['output'] ?? null) && str_contains($branchCmd['output'], 'already exists')));
    }

    public function mergeBranch(Site $site, string $from, string $into): bool
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env instanceof Environment) {
            return false;
        }

        $this->runGitCommand($env, ['fetch', 'origin']);
        $this->runGitCommand($env, ['checkout', $into]);
        if (! $this->runGitCommand($env, ['merge', '--no-edit', "origin/{$from}"])['success']) {
            return false;
        }
        // Reporting a merge that never reached origin would let the next deploy reset over it.
        if (! $this->runGitCommand($env, ['push', 'origin', $into])['success']) {
            $this->runGitCommand($env, ['reset', '--hard', "origin/{$into}"]);

            return false;
        }

        return true;
    }

    /**
     * @param  array<mixed>  $args
     * @return array<mixed>
     */
    public function runGitCommand(Environment $env, array $args): array
    {
        $args = array_values(array_map(fn (mixed $arg): string => is_scalar($arg) ? (string) $arg : '', $args));
        $remote = $this->remoteGitOperation($args);
        if ($remote !== null) {
            return match ($remote['command']) {
                'fetch' => $this->gitFetch($env, $remote['prune']),
                'push' => $this->gitPush($env, $remote['source'], $remote['destination'], $remote['set_upstream']),
                default => ['success' => false, 'output' => 'Unsupported git remote operation.', 'exit_code' => 1],
            };
        }

        $hardReset = ($args[0] ?? null) === 'reset' && in_array('--hard', $args, true);
        if ($hardReset) {
            $this->exec($env, ['sh', '-c', self::UNLOCK_SITES_DEFAULT], timeout: 30);
        }
        $result = $this->exec($env, ['git', ...$args], timeout: 120, rawStdoutOnSuccess: ($args[0] ?? null) === 'show');
        if ($hardReset && $result['success']) {
            $this->exec($env, ['sh', '-c', self::UNLOCK_SITES_DEFAULT . "\n" . RealSiteProvisioningService::lifnaSettingsIncludeScript($this->docrootOf($env))], timeout: 30);
        }

        return $result;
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
        return $this->exec($env, ['vendor/bin/drush', 'sql:cli'], stdin: $sql, timeout: 300);
    }

    /** @return array<mixed> */
    public function dumpCodebase(Environment $env, string $outputPath): array
    {
        throw $this->unavailable('Exports');
    }

    public function streamExportComponent(Environment $env, string $type, callable $consumer): array
    {
        return $this->streamExportComponents($env, [$type => $consumer]);
    }

    #[\Override]
    public function streamExportComponents(Environment $env, array $consumers, ?array $scrubRules = null): array
    {
        $pods = app(PodBackupService::class);
        if (($blocker = $pods->blockerFor($env)) !== null) {
            throw new ServerExecutionUnavailableException("Exports on Pods are cut from a fresh backup, and backups can't run: {$blocker}");
        }
        $kinds = [];
        foreach (array_keys($consumers) as $type) {
            $kinds[$type] = match ($type) {
                'database' => 'db',
                'files' => 'files',
                'code' => 'code',
                default => throw new \RuntimeException('Unsupported export component.'),
            };
        }
        $chosen = $pods->canCopyParts($env);
        if ((isset($kinds['code']) || $scrubRules !== null) && ! $chosen) {
            throw new ServerExecutionUnavailableException(self::CODE_EXPORT_NEEDS_UPDATE);
        }

        // A Pod can't stream a dump back to Core, so the export is cut from one fresh backup the
        // Pod seals and uploads, and that backup is thrown away once the export has it.
        $backups = app(BackupService::class);
        $snapshot = $backups->createExportSnapshot($this->siteOf($env), $env, $chosen ? array_values($kinds) : PodBackupService::RESTORE_POINT, $scrubRules);
        try {
            if ($snapshot->status !== 'complete') {
                return ['success' => false, 'output' => 'The backup this export is cut from failed: ' . trim((string) $snapshot->notes), 'exit_code' => 1];
            }
            foreach ($consumers as $type => $consumer) {
                $backups->streamArchive($snapshot, $kinds[$type], $consumer);
            }
        } finally {
            $backups->discardBackup($snapshot);
        }

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    /** @return array<mixed> */
    public function activateRelease(Environment $env, string $archivePath): array
    {
        throw $this->unavailable('Release deploys');
    }

    /** @return array<mixed> */
    public function syncCodebase(Environment $source, Environment $target): array
    {
        // The files pass through Core, so the two environments may be on different Pods.
        $files = [];
        foreach (['composer.json', 'composer.lock'] as $file) {
            $read = $this->execRaw($source, ['cat', $file], [], null, 60);
            if (! $read['ran'] || $read['exit_code'] !== 0 || $read['stdout_truncated']) {
                $why = match (true) {
                    ! $read['ran'] => $read['error'],
                    $read['stdout_truncated'] => 'it is larger than a Pod returns in one command.',
                    default => trim($read['stderr']),
                };

                return ['success' => false, 'output' => $this->sanitiseLogOutput("Could not read {$file} from {$source->name}: {$why}"), 'exit_code' => 1];
            }
            $files[$file] = $read['stdout'];
        }
        foreach ($files as $file => $contents) {
            $write = $this->exec($target, ['sh', '-c', 'cat > "$1"', 'sh', $file], stdin: $contents, timeout: 60);
            if (! $write['success']) {
                return $write;
            }
        }

        return $this->runComposerInstall($target);
    }

    public function connectRepository(Environment $env): array
    {
        $site = $this->siteOf($env);
        $server = $this->serverOf($env);
        $live = $env->status === 'active';
        // A running site must not go down for this: refuse up front, before anything changes, when its
        // Pod can't swap the runner in place.
        if ($live && ! $server->hasCapabilities([self::REFRESH_RUNNER_GIT])) {
            return ['success' => false, 'output' => "Nothing was changed. Pod {$server->name} needs an agent update that offers " . self::REFRESH_RUNNER_GIT . ' to connect a repository without taking the site offline. Run lifna:upgrade-pod-agents --server=' . $server->slug . ', then try again.', 'exit_code' => 1, 'branches' => []];
        }
        $attach = $this->exec($env, ['sh', '-c', TenantGitMirror::attachScript()], [
            'LIFNA_BRANCH' => (string) ($env->branch ?: $site->git_default_branch),
            'LIFNA_ORIGIN' => TenantGitMirror::remoteUrl($site),
        ], timeout: 600);
        if (! $attach['success']) {
            return [...$attach, 'branches' => []];
        }

        // Later deploys sync from the environment's mirror, so the runner needs it mounted. A live site
        // gets a replacement runner that only takes over once it is healthy, and the original comes back
        // otherwise; a stopped environment has no visitors, so it is simply recreated.
        $mounted = $live ? $this->mountMirrorOnLiveRunner($site, $env) : $this->createEnvironment($site, $env);
        if ($mounted !== true) {
            return ['success' => false, 'output' => is_string($mounted) ? $mounted : (string) ($env->fresh()?->health_message ?: 'Could not start the environment with the repository mirror.'), 'exit_code' => 1, 'branches' => []];
        }
        $sync = $this->syncCheckoutFromMirror($env, prune: true);
        if (! $sync['success']) {
            return [...$sync, 'branches' => []];
        }
        $heads = $this->exec($env, ['git', 'for-each-ref', '--format=%(refname:lstrip=3)', 'refs/remotes/origin/'], timeout: 60);
        $branches = $heads['success']
            ? array_values(array_filter(array_map(trim(...), explode("\n", $heads['output'])), fn (string $b): bool => $b !== '' && $b !== 'HEAD'))
            : [];

        return ['success' => $heads['success'], 'output' => trim($attach['output'] . "\n" . $heads['output']), 'exit_code' => $heads['exit_code'], 'branches' => $branches];
    }

    /**
     * Fetches the site's repository into the environment's mirror volume on its Pod.
     *
     * @param  array<string, mixed>  $spec
     * @return array{git: array{mirror_volume: string, url: string, branch: string}|null, error: string, run: array{success: bool, result: array<string, mixed>, error: string|null, job: PodJob}|null}
     */
    private function fetchIntoMirror(Site $site, Environment $env, array $spec): array
    {
        $token = $this->gitTokenFor($site);
        if ($site->type === 'github' && blank($token)) {
            return ['git' => null, 'error' => 'GitHub token missing. Reconnect GitHub and retry provisioning.', 'run' => null];
        }
        $volume = is_string($spec['volume'] ?? null) ? $spec['volume'] : '';
        $mirror = $this->mirror->volumeFor($volume);
        $url = TenantGitMirror::remoteUrl($site);
        $run = $this->runner->run($this->serverOf($env), 'git.fetch', [
            'site' => $site->slug,
            'volume' => $mirror,
            'image' => $spec['image'] ?? null,
            'url' => $url,
            'token' => (string) $token,
        ], $env, 600);
        if (! $run['success']) {
            return ['git' => null, 'error' => 'Could not fetch the git repository: ' . $run['error'], 'run' => $run];
        }

        return ['git' => ['mirror_volume' => $mirror, 'url' => $url, 'branch' => (string) ($env->branch ?: $site->git_default_branch)], 'error' => '', 'run' => $run];
    }

    /**
     * Mounts the mirror on a running environment through the Pod's transactional runner refresh, so the
     * site keeps serving from its current container until the replacement passes its health checks.
     *
     * @return true|string true once the mirror is mounted, otherwise why not
     */
    private function mountMirrorOnLiveRunner(Site $site, Environment $env): true|string
    {
        $server = $this->serverOf($env);
        $spec = $this->podSpec($site, $env);
        $fetched = $this->fetchIntoMirror($site, $env, $spec);
        if (! is_array($fetched['git'])) {
            return $fetched['error'];
        }
        $host = (string) parse_url($spec['url'], PHP_URL_HOST);
        $minor = $this->spec->phpVersionFor($env);
        $run = $this->runner->run($server, 'environment.refresh-runner', array_filter([
            'site' => $site->slug,
            'container' => $this->containerNameFor($env),
            'volume' => $spec['volume'],
            'network' => 'lifna-' . $site->slug . '-net',
            'image' => $spec['image'],
            'php_version' => $minor,
            'minimum_php' => $this->images->minimumPhpFor($minor),
            'host' => $host,
            'route_host' => filled(config('lifna.pod.acme_email')) ? $host : null,
            'health_timeout_seconds' => self::REFRESH_HEALTH_SECONDS,
            'rollback_timeout_seconds' => self::REFRESH_ROLLBACK_SECONDS,
            'git' => $fetched['git'],
        ], fn (mixed $v): bool => $v !== null && $v !== ''), $env, self::REFRESH_PREPARE_SECONDS + self::REFRESH_HEALTH_SECONDS + self::REFRESH_ROLLBACK_SECONDS + 120, idempotent: false, operationVersion: 2);

        $outcome = is_string($run['result']['outcome'] ?? null) ? $run['result']['outcome'] : null;
        if ($run['success'] && in_array($outcome, ['updated', 'already_current'], true)) {
            return true;
        }
        $error = $run['error'] ?? ($run['result']['error'] ?? '');
        $why = is_scalar($error) ? (string) $error : '';

        return match ($outcome) {
            'rolled_back', 'preflight_failed' => "The site kept running on its current container, unchanged: {$why}",
            'rollback_failed' => "The new container failed and putting the old one back also failed; the site needs manual recovery: {$why}",
            default => "The Pod did not report how mounting the repository ended; check the environment before trying again. {$why}",
        };
    }

    public function finishRepositoryConnection(Environment $env, bool $rollBack): array
    {
        $result = $this->exec($env, ['sh', '-c', TenantGitMirror::finishScript($rollBack)], timeout: 120);

        return ['success' => $result['success'], 'output' => $result['output']];
    }

    public function scrubGitCredentials(Environment $env, bool $recreate = false): array
    {
        // Pods clone from the read-only mirror, so no credential ever reaches the container.
        return ['success' => true, 'token_in_container_env' => false, 'recreated' => false, 'output' => 'Pods never put git credentials in the container.'];
    }

    /**
     * Checks, and with $recreate replaces, the environment's runner through the Pod's
     * transactional environment.refresh-runner operation. Never recreates the environment: a Pod
     * without that operation is refused, not sent the old destructive recreate.
     *
     * @return array<string, mixed>
     */
    public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
    {
        $server = $this->serverOf($env);
        $site = $this->siteOf($env);
        $container = $this->containerNameFor($env);
        $image = $this->images->resolve($this->spec->runnerImageFor($env));
        $digest = preg_match('/@(sha256:[a-f0-9]{64})$/', $image, $m) === 1 ? $m[1] : null;
        $base = ['requested_image' => $image, 'requested_digest' => $digest];

        $pending = $this->unresolvedRefresh($env);
        if ($pending instanceof PodJob && ! $pending->isFinal()) {
            return $this->refreshOutcome($env, 'recovery_pending', $base + ['output' => "{$container}: an earlier runner refresh (job {$pending->job_id}) has not reported back yet; not starting another."]);
        }

        $run = $this->runner->run($server, 'environment.health', ['container' => $container], $env, 60);
        if (! $run['success']) {
            return $base + ['success' => false, 'stale' => true, 'recreated' => false, 'outcome' => null, 'output' => "Could not inspect {$container}: " . $run['error']];
        }
        $health = $run['result'];
        $txn = is_array($health['runner_transaction'] ?? null) ? $health['runner_transaction'] : null;
        if (($txn['unresolved'] ?? false) === true || ($pending instanceof PodJob && ($health['exists'] ?? false) !== true)) {
            $stage = is_string($txn['stage'] ?? null) ? $txn['stage'] : 'unknown';

            return $this->refreshOutcome($env, 'recovery_pending', $base + ['output' => "{$container}: an earlier runner refresh is unresolved on the Pod (stage {$stage}); it needs recovery before another update."]);
        }
        if (($health['exists'] ?? false) !== true) {
            return $base + ['success' => false, 'stale' => true, 'recreated' => false, 'outcome' => null, 'output' => "{$container} does not exist on Pod {$server->name}."];
        }

        $current = $digest !== null && $this->runsDigest($health, $image, $digest);
        $base['previous_image_id'] = is_string($health['image_id'] ?? null) ? $health['image_id'] : null;
        if ($current) {
            return $base + ['success' => true, 'stale' => false, 'recreated' => false, 'outcome' => 'already_current', 'resulting_image_id' => $base['previous_image_id'], 'output' => "{$container} runs the current {$image}."];
        }
        if (! $recreate) {
            $why = $digest === null ? "no digest is known for {$image}" : (isset($health['repo_digests']) && is_string($health['image'] ?? null) ? "it runs {$health['image']}" : 'this Pod cannot report verified image digests yet');

            return $base + ['success' => true, 'stale' => true, 'recreated' => false, 'outcome' => null, 'output' => "{$container} is not verified to run {$image}: {$why}."];
        }

        $refusal = match (true) {
            $digest === null => "No trusted digest for {$image}; a security update needs a digest-pinned runner.",
            ! $server->hasCapabilities([self::REFRESH_RUNNER]) => "Pod {$server->name} runs agent v" . ltrim((string) $server->pod_version, 'v') . ' and needs an agent update that offers ' . self::REFRESH_RUNNER . ' before its runners can be replaced safely. Run lifna:upgrade-pod-agents --server=' . $server->slug . ' to see why it has not updated.',
            default => $this->backupRefusal($env),
        };
        if ($refusal !== null) {
            return $this->refreshOutcome($env, 'preflight_failed', $base + ['output' => "{$container}: {$refusal}"]);
        }

        $spec = $this->spec->runtimeSpec($site, $env);
        $host = (string) parse_url($spec['url'], PHP_URL_HOST);
        $minor = $this->spec->phpVersionFor($env);
        $jobTimeout = self::REFRESH_PREPARE_SECONDS + self::REFRESH_HEALTH_SECONDS + self::REFRESH_ROLLBACK_SECONDS + 120;
        $run = $this->runner->run($server, 'environment.refresh-runner', array_filter([
            'site' => $site->slug,
            'container' => $container,
            'volume' => $spec['volume'],
            'network' => 'lifna-' . $site->slug . '-net',
            'image' => $image,
            'require_digest' => true,
            'php_version' => $minor,
            'minimum_php' => $this->images->minimumPhpFor($minor),
            'host' => $host,
            'route_host' => filled(config('lifna.pod.acme_email')) ? $host : null,
            'health_timeout_seconds' => self::REFRESH_HEALTH_SECONDS,
            'rollback_timeout_seconds' => self::REFRESH_ROLLBACK_SECONDS,
        ], fn (mixed $v): bool => $v !== null && $v !== ''), $env, $jobTimeout, idempotent: false);

        $result = $run['result'];
        $outcome = is_string($result['outcome'] ?? null) ? $result['outcome'] : null;
        if ($outcome === null) {
            // The Pod reports an outcome for everything after validation. Without one, a failed
            // job was refused before it touched anything; anything else (lost, timed out, no
            // answer in time) leaves the end unknown.
            $outcome = $run['job']->status === 'failed' ? 'preflight_failed' : 'recovery_pending';
        }
        $details = array_filter([
            'previous_image_id' => $result['previous_image_id'] ?? $base['previous_image_id'],
            'resulting_image_id' => $result['resulting_image_id'] ?? null,
            'failed_stage' => $result['failed_stage'] ?? null,
            'php_version' => $result['php_version'] ?? null,
            'transaction_id' => $result['transaction_id'] ?? null,
            'rollback_health' => is_array($result['rollback'] ?? null) ? ($result['rollback']['health'] ?? null) : null,
            'cleanup_error' => $result['cleanup_error'] ?? null,
        ], fn (mixed $v): bool => $v !== null);
        $error = $run['error'] ?? ($result['error'] ?? '');
        $why = is_scalar($error) ? (string) $error : '';
        $output = match ($outcome) {
            'updated' => "{$container} now runs {$image}" . (is_string($details['php_version'] ?? null) ? " (PHP {$details['php_version']})" : '') . '.' . (is_string($details['cleanup_error'] ?? null) ? " The old container could not be removed yet: {$details['cleanup_error']}" : ''),
            'already_current' => "{$container} runs the current {$image}.",
            'preflight_failed' => "{$container} was not changed: {$why}",
            'rolled_back' => "{$container} failed the update at " . (is_string($details['failed_stage'] ?? null) ? $details['failed_stage'] : 'an unknown stage') . " and was rolled back to its previous runner, which may still be vulnerable: {$why}",
            'rollback_failed' => "{$container} failed the update and the rollback failed; manual recovery is needed: {$why}",
            default => "{$container}: the Pod did not report how the runner refresh ended; treat recovery as pending. {$why}",
        };

        return $this->refreshOutcome($env, $outcome, $base + $details + ['output' => $output]);
    }

    /**
     * Records the outcome on the environment without confusing availability with patch status:
     * only a failed rollback marks the environment failed, because only then may it be down.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function refreshOutcome(Environment $env, string $outcome, array $details): array
    {
        $ok = in_array($outcome, ['updated', 'already_current'], true);
        $output = is_string($details['output'] ?? null) ? $details['output'] : '';
        $update = ['runner_update_outcome' => $outcome, 'runner_update_message' => substr($output, 0, 4000), 'runner_update_at' => now()];
        if ($outcome === 'rollback_failed') {
            $update += ['status' => 'failed', 'health_ok' => false, 'health_message' => substr($output, 0, 4000)];
        }
        $env->update($update);
        if (! $ok) {
            Log::warning('[POD] Runner refresh did not update the environment', ['environment' => $env->id, 'outcome' => $outcome, 'stage' => $details['failed_stage'] ?? null]);
        }

        return $details + ['success' => $ok, 'stale' => $outcome !== 'updated' && $outcome !== 'already_current', 'recreated' => $outcome === 'updated', 'outcome' => $outcome];
    }

    /**
     * The registry digests Docker verified for the image the container actually runs; the
     * reference string or a label alone could name a tag that has moved since.
     *
     * @param  array<string, mixed>  $health
     */
    private function runsDigest(array $health, string $image, string $digest): bool
    {
        $repo = (string) preg_replace('/(:[A-Za-z0-9._-]+)?@sha256:[a-f0-9]{64}$/', '', $image);
        foreach ((array) ($health['repo_digests'] ?? []) as $repoDigest) {
            if (is_string($repoDigest) && ltrim(str_replace(['docker.io/', 'library/'], '', $repoDigest), '/') === ltrim(str_replace(['docker.io/', 'library/'], '', "{$repo}@{$digest}"), '/')) {
                return true;
            }
        }

        return false;
    }

    /** An earlier refresh whose end is unknown or needs recovery. */
    private function unresolvedRefresh(Environment $env): ?PodJob
    {
        $job = PodJob::where('environment_id', $env->id)->where('operation', 'environment.refresh-runner')->latest('id')->first();
        if (! $job instanceof PodJob) {
            return null;
        }
        $outcome = $job->result['outcome'] ?? null;

        return ! $job->isFinal()
            || in_array($outcome, ['rollback_failed', 'recovery_pending'], true)
            || ($outcome === null && in_array($job->status, ['lost', 'timed_out', 'cancelled'], true))
            ? $job : null;
    }

    private function backupRefusal(Environment $env): ?string
    {
        $hours = config()->integer('lifna.docker.runner_refresh_backup_hours', 24);
        if ($hours <= 0 || ! $env->isProduction()) {
            return null;
        }
        $recent = Backup::where('environment_id', $env->id)->where('status', 'complete')->where('type', '!=', 'export')->where('created_at', '>=', now()->subHours($hours))->exists();

        return $recent ? null : "Production needs a completed backup from the last {$hours} hours before its runner is replaced. Take one, then retry.";
    }

    public function unsupportedSiteReason(Site $site): ?string
    {
        if (filled($site->git_remote_url) && ! str_starts_with(TenantGitMirror::remoteUrl($site), 'https://')) {
            return 'Pods can only fetch git repositories over https.';
        }

        return null;
    }

    /**
     * Same names and credentials as Core's own MariaDB sidecar, so an environment keeps its
     * database settings whichever host runs it.
     *
     * @return array<string, mixed>
     */
    private function databaseParams(Site $site, Environment $env): array
    {
        if (! $site->getDbRootPasswordDecrypted()) {
            $site->update(['db_root_password' => bin2hex(random_bytes(24))]);
        }
        $slug = (string) preg_replace('/[^a-z0-9_]/', '_', (string) $env->slug);
        $env->db_name = $env->db_name ?: 'drupal_' . $slug;
        $env->db_user = $env->db_user ?: 'drupal_' . substr($slug, 0, 14);
        if (! $env->getDbPasswordDecrypted()) {
            $env->db_password = bin2hex(random_bytes(20));
        }
        $env->save();

        return [
            'site' => $site->slug,
            'container' => 'lifna-' . $site->slug . '-db',
            'volume' => $this->mariadbVolumeName($site),
            'network' => 'lifna-' . $site->slug . '-net',
            'image' => config()->string('lifna.mariadb.image', 'mariadb:11'),
            'root_password' => $site->getDbRootPasswordDecrypted(),
            'database' => $env->db_name,
            'user' => $env->db_user,
            'password' => $env->getDbPasswordDecrypted(),
            'wait_seconds' => 120,
        ];
    }

    private function mariadbVolumeName(Site $site): string
    {
        return 'lifna-' . $site->slug . '-db-' . $site->id . '-data';
    }

    private function gitTokenFor(Site $site): ?string
    {
        if ($site->git_provider === 'github' || $site->type === 'github') {
            return $this->github->siteToken($site, readOnly: true);
        }

        return $site->getGitTokenDecrypted() ?: null;
    }

    /** @param  array{job: PodJob}|null  $run */
    private function failEnvironment(Environment $env, string $message, ?array $run = null): bool
    {
        $env->update(['status' => 'failed', 'health_message' => substr($message, 0, 4000)]);
        Log::error('[POD] Environment create failed', ['environment' => $env->id, 'job' => $run['job']->job_id ?? null, 'error' => $message]);

        return false;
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
                'max_memory_mb' => $this->memory->cacheLimitFor($site, $this->serverOf($env)),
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
            // Sent when off too, so the Pod removes the environment's RabbitMQ and its queues.
            'rabbitmq' => array_merge([
                'enabled' => (bool) $site->rabbitmq_enabled,
                'container' => $this->rabbitmqContainerNameFor($env),
                'volume' => $this->rabbitmqVolumeNameFor($env),
            ], $site->rabbitmq_enabled ? [
                'image' => config()->string('lifna.rabbitmq.image'),
                'memory' => config()->string('lifna.rabbitmq.memory'),
                'env' => $this->spec->rabbitmqEnv($env),
            ] : []),
            'limits' => filled(config('lifna.pod.environment_memory')) ? ['memory' => config()->string('lifna.pod.environment_memory')] : null,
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

    /**
     * The runtime spec with the runner pinned by digest, so the Pod fetches the build Core means.
     *
     * @return array{container: string, volume: string, image: string, url: string, labels: array<string, string>, env: array<string, string>}
     */
    private function podSpec(Site $site, Environment $env): array
    {
        $spec = $this->spec->runtimeSpec($site, $env);
        $spec['image'] = $this->images->resolve($spec['image']);

        return $spec;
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

    private const string UNLOCK_SITES_DEFAULT = 'for d in /var/www/html/web/sites/default /var/www/html/public_html/sites/default /var/www/html/sites/default; do '
        . 'if [ -d "$d" ]; then chmod u+w "$d" 2>/dev/null; find "$d" -maxdepth 1 -type f \\( -name settings.php -o -name services.yml \\) -exec chmod u+w {} + 2>/dev/null; fi; done; true';

    /**
     * @param  list<string>  $argv
     * @param  array<string, string>  $vars
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function exec(Environment $env, array $argv, array $vars = [], ?string $stdin = null, int $timeout = 300, bool $rawStdoutOnSuccess = false): array
    {
        $run = $this->execRaw($env, $argv, $vars, $stdin, $timeout);
        if (! $run['ran']) {
            return ['success' => false, 'output' => $this->sanitiseLogOutput($run['error']), 'exit_code' => 1];
        }
        $success = $run['exit_code'] === 0;
        // Callers that read a file through git (composer.lock) need stdout exactly as it is.
        $output = $success && $rawStdoutOnSuccess ? $run['stdout'] : $this->sanitiseLogOutput($run['stdout'] . $run['stderr']);

        return ['success' => $success, 'output' => $output, 'exit_code' => $run['exit_code']];
    }

    /**
     * @param  list<string>  $argv
     * @param  array<string, string>  $vars
     * @return array{ran: bool, error: string, exit_code: int, stdout: string, stderr: string, stdout_truncated: bool}
     */
    private function execRaw(Environment $env, array $argv, array $vars, ?string $stdin, int $timeout): array
    {
        $server = $this->serverOf($env);
        if (! $server->hasCapabilities([self::EXEC])) {
            throw new ServerExecutionUnavailableException("Pod {$server->name} needs an agent update to run commands. Set LIFNA_POD_AGENT_VERSION to the latest release and Re-enrol the Pod.");
        }
        $params = ['site' => $this->siteOf($env)->slug, 'container' => $this->containerNameFor($env), 'argv' => $argv];
        if ($vars !== []) {
            $params['env'] = $vars;
        }
        if ($stdin !== null) {
            $params['stdin'] = $stdin;
        }
        $run = $this->runner->run($server, 'environment.exec', $params, $env, $timeout, idempotent: false);
        $result = $run['result'];
        $exit = $result['exit_code'] ?? null;

        return [
            'ran' => $run['success'],
            'error' => (string) $run['error'],
            'exit_code' => is_int($exit) ? $exit : 1,
            'stdout' => is_string($result['stdout'] ?? null) ? $result['stdout'] : '',
            'stderr' => is_string($result['stderr'] ?? null) ? $result['stderr'] : '',
            'stdout_truncated' => ($result['stdout_truncated'] ?? false) === true,
        ];
    }

    /**
     * Same recognition as Core's own hosts: only `fetch … origin` and `push … origin <ref>` talk
     * to the remote, so only those go through the mirror.
     *
     * @param  list<string>  $args
     * @return array{command: 'fetch', prune: bool}|array{command: 'push', source: string, destination: string, set_upstream: bool}|array{command: 'unsupported'}|null
     */
    private function remoteGitOperation(array $args): ?array
    {
        $command = $args[0] ?? null;
        if (! in_array($command, ['fetch', 'push'], true)) {
            return null;
        }
        $flags = [];
        $positional = [];
        foreach (array_slice($args, 1) as $arg) {
            if (str_starts_with($arg, '-')) {
                $flags[] = $arg;
            } else {
                $positional[] = $arg;
            }
        }
        if (($positional[0] ?? null) !== 'origin') {
            return null;
        }
        if ($command === 'fetch') {
            return ['command' => 'fetch', 'prune' => in_array('--prune', $flags, true) || in_array('-p', $flags, true)];
        }
        $refspec = $positional[1] ?? null;
        if ($refspec === null || count($positional) > 2) {
            return ['command' => 'unsupported'];
        }
        [$source, $destination] = str_contains($refspec, ':') ? explode(':', $refspec, 2) : [$refspec, $refspec];

        return [
            'command' => 'push',
            'source' => $source,
            'destination' => (string) preg_replace('#^refs/heads/#', '', $destination),
            'set_upstream' => in_array('--set-upstream', $flags, true) || in_array('-u', $flags, true),
        ];
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    private function gitFetch(Environment $env, bool $prune): array
    {
        $site = $this->siteOf($env);
        if (blank($site->git_remote_url)) {
            return ['success' => false, 'output' => 'This site has no git remote configured.', 'exit_code' => 1];
        }
        $spec = $this->podSpec($site, $env);
        $run = $this->runner->run($this->serverOf($env), 'git.fetch', [
            'site' => $site->slug,
            'volume' => $this->mirror->volumeFor($spec['volume']),
            'image' => $spec['image'],
            'url' => TenantGitMirror::remoteUrl($site),
            'token' => (string) $this->gitTokenFor($site),
        ], $env, 600);
        if (! $run['success']) {
            return ['success' => false, 'output' => $this->sanitiseLogOutput((string) $run['error']), 'exit_code' => 1];
        }

        return $this->syncCheckoutFromMirror($env, $prune);
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    private function gitPush(Environment $env, string $source, string $destination, bool $setUpstream): array
    {
        $site = $this->siteOf($env);
        $server = $this->serverOf($env);
        if (blank($site->git_remote_url)) {
            return ['success' => false, 'output' => 'This site has no git remote configured.', 'exit_code' => 1];
        }
        if (! $server->hasCapabilities([self::GIT_PUSH])) {
            throw new ServerExecutionUnavailableException("Pod {$server->name} needs an agent update to push. Set LIFNA_POD_AGENT_VERSION to the latest release and Re-enrol the Pod.");
        }
        $token = ($site->git_provider === 'github' || $site->type === 'github') ? $this->github->siteToken($site) : ($site->getGitTokenDecrypted() ?: null);
        if (blank($token)) {
            return ['success' => false, 'output' => 'No git credential can push to this repository. Reconnect it and retry.', 'exit_code' => 1];
        }
        $spec = $this->podSpec($site, $env);
        $run = $this->runner->run($server, 'git.push', [
            'site' => $site->slug,
            'volume' => $spec['volume'],
            'mirror' => $this->mirror->volumeFor($spec['volume']),
            'image' => $spec['image'],
            'url' => TenantGitMirror::remoteUrl($site),
            'token' => $token,
            'source' => $source,
            'destination' => $destination,
        ], $env, 600, idempotent: false);
        if (! $run['success']) {
            return ['success' => false, 'output' => $this->sanitiseLogOutput((string) $run['error']), 'exit_code' => 1];
        }
        $sync = $this->syncCheckoutFromMirror($env, prune: false);
        if ($sync['success'] && $setUpstream) {
            $this->exec($env, ['git', 'branch', '--set-upstream-to=origin/' . $destination, $source], timeout: 60);
        }
        $output = $run['result']['output'] ?? '';

        return ['success' => true, 'output' => $this->sanitiseLogOutput(trim(is_string($output) ? $output : '')), 'exit_code' => 0];
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    private function syncCheckoutFromMirror(Environment $env, bool $prune): array
    {
        $args = array_values(array_filter(['git', 'fetch', $prune ? '--prune' : null, TenantGitMirror::MIRROR_PATH, '+refs/heads/*:refs/remotes/origin/*']));
        $result = $this->exec($env, $args, timeout: 300);
        // A local fetch records the mirror path in FETCH_HEAD; nothing in the checkout should point at Lifna internals.
        $this->exec($env, ['rm', '-f', '.git/FETCH_HEAD'], timeout: 30);

        return $result;
    }

    private function docrootOf(Environment $env): string
    {
        return filled($env->drupal_docroot) ? (string) $env->drupal_docroot : '/var/www/html/web';
    }

    private function unavailable(string $what): ServerExecutionUnavailableException
    {
        return new ServerExecutionUnavailableException("{$what} is not available for environments on Pods yet.");
    }
}
