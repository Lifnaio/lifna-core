<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\Infrastructure\PodDns;
use Illuminate\Support\Facades\Log;

/**
 * Runs environment operations on the Pod that hosts the environment, through signed Pod jobs.
 * The lifecycle, git, Composer, SQL and deploy and build commands are supported; everything else stops with
 * ServerExecutionUnavailableException rather than falling back to Core's own Docker.
 */
class PodSiteProvisioningService extends SiteProvisioningService
{
    private const int ENSURE_WAIT_SECONDS = 900;

    public const string ENSURE = 'environment.ensure@1';

    public const string GIT_FETCH = 'git.fetch@1';

    public const string DATABASE = 'database.ensure@1';

    public const string EXEC = 'environment.exec@1';

    public const string GIT_PUSH = 'git.push@1';

    public function __construct(
        private readonly PodJobRunner $runner,
        private readonly RealSiteProvisioningService $spec,
        private readonly SiteSettingsGenerator $settings,
        private readonly TenantGitMirror $mirror,
        private readonly GitHubService $github,
        private readonly PodDns $dns,
        private readonly RunnerImageResolver $images,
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
            $token = $this->gitTokenFor($site);
            if ($site->type === 'github' && blank($token)) {
                return $this->failEnvironment($env, 'GitHub token missing. Reconnect GitHub and retry provisioning.');
            }
            $mirror = $this->mirror->volumeFor($spec['volume']);
            $url = TenantGitMirror::remoteUrl($site);
            $run = $this->runner->run($server, 'git.fetch', [
                'site' => $site->slug,
                'volume' => $mirror,
                'image' => $spec['image'],
                'url' => $url,
                'token' => (string) $token,
            ], $env, 600);
            if (! $run['success']) {
                return $this->failEnvironment($env, 'Could not fetch the git repository: ' . $run['error'], $run);
            }
            $git = ['mirror_volume' => $mirror, 'url' => $url, 'branch' => $env->branch ?: $site->git_default_branch];
        }

        // The Pod requests the certificate as soon as the environment starts, so the name must resolve to it first.
        $this->dns->point((string) parse_url($spec['url'], PHP_URL_HOST), $server);
        $run = $this->runner->run($server, 'environment.ensure', $this->runtimeParams($site, $env, $spec + ['wait_seconds' => self::ENSURE_WAIT_SECONDS, 'git' => $git]), $env, self::ENSURE_WAIT_SECONDS + 300);
        if (! $run['success']) {
            return $this->failEnvironment($env, (string) $run['error'], $run);
        }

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
        $env->update(['status' => 'deleting', 'server_path' => null, 'drupal_docroot' => null, 'health_ok' => false]);
        $run = $this->runner->run($this->serverOf($env), 'resources.remove', [
            'site' => $this->siteOf($env)->slug,
            'containers' => [$spec['container'], $this->meilisearchContainerNameFor($env)],
            'volumes' => [$spec['volume'], $this->meilisearchVolumeNameFor($env), $this->mirror->volumeFor($spec['volume'])],
        ], $env, 300);
        if (! $run['success']) {
            Log::error('[POD] Environment delete failed', ['environment' => $env->id, 'error' => $run['error']]);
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
            'containers' => [$spec['container'], $this->meilisearchContainerNameFor($env)],
            'volumes' => [$spec['volume'], $this->meilisearchVolumeNameFor($env), $this->mirror->volumeFor($spec['volume'])],
        ], $env, 300);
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
        return $this->exec($env, ['sh', '-lc', 'rm -rf vendor && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader'], ['COMPOSER_ALLOW_SUPERUSER' => '1'], timeout: 600);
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
        throw $this->unavailable('Restarting the installer');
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

    public function scrubGitCredentials(Environment $env, bool $recreate = false): array
    {
        // Pods clone from the read-only mirror, so no credential ever reaches the container.
        return ['success' => true, 'token_in_container_env' => false, 'recreated' => false, 'output' => 'Pods never put git credentials in the container.'];
    }

    public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
    {
        $container = $this->containerNameFor($env);
        $image = $this->images->resolve($this->spec->runnerImageFor($env));
        $run = $this->runner->run($this->serverOf($env), 'environment.health', ['container' => $container], $env, 60);
        if (! $run['success']) {
            return ['success' => false, 'stale' => false, 'recreated' => false, 'output' => "Could not inspect {$container}: " . $run['error']];
        }

        // Pods pull a tag only when they have no copy of it, so the same tag can hide an old
        // image; only a digest-pinned reference proves the container runs the published build.
        $running = $run['result']['image'] ?? null;
        if (str_contains($image, '@sha256:') && $running === $image) {
            return ['success' => true, 'stale' => false, 'recreated' => false, 'output' => "{$container} runs the current {$image}."];
        }

        if (! $recreate) {
            return ['success' => true, 'stale' => true, 'recreated' => false, 'output' => "{$container} may run an older runner image than {$image}."];
        }

        $recreated = $this->createEnvironment($this->siteOf($env), $env);

        return [
            'success' => $recreated,
            'stale' => ! $recreated,
            'recreated' => $recreated,
            'output' => $recreated ? "{$container} recreated on {$image}." : ($env->fresh()?->health_message ?: "Failed to recreate {$container}."),
        ];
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

    /** @param  array{job: \App\Models\PodJob}|null  $run */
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
