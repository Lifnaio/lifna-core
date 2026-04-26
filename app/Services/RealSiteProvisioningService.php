<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Real provisioning service: launches Drupal containers via the host Docker socket.
 *
 * Each environment becomes one container running the lifna/drupal-runner image.
 * Traefik labels make it routable at <env-host>.<site-slug>.<domain>.
 * Drupal codebase + SQLite DB live in a named volume per environment.
 */
class RealSiteProvisioningService extends SiteProvisioningService
{
    public function provisionSite(Site $site): bool
    {
        Log::info("[REAL] Provisioning site: {$site->slug}");
        $this->ensureNetwork();

        return true;
    }

    public function createEnvironment(Site $site, Environment $env): bool
    {
        $container = $this->containerName($site, $env);
        $volume = $this->volumeName($site, $env);
        $host = $this->hostnameFor($site, $env);

        Log::info("[REAL] Creating environment container {$container} for {$host}");

        $this->ensureNetwork();
        $this->ensureVolume($volume);

        // Tear down any stale container with the same name (idempotent re-runs)
        $this->dockerRm($container);

        $traefikRule = "Host(`{$host}`)";
        $serviceName = $container;

        $args = [
            config('lifna.docker.binary'), 'run', '-d',
            '--name', $container,
            '--restart', 'unless-stopped',
            '--network', config('lifna.docker.network'),
            '--label', 'traefik.enable=true',
            '--label', "traefik.http.routers.{$serviceName}.rule={$traefikRule}",
            '--label', "traefik.http.routers.{$serviceName}.entrypoints=web",
            '--label', "traefik.http.services.{$serviceName}.loadbalancer.server.port=80",
            '--label', "lifna.site={$site->slug}",
            '--label', "lifna.environment={$env->slug}",
            '-v', "{$volume}:/var/www/html",
            '-e', 'LIFNA_SITE_NAME=' . $site->name,
            '-e', 'LIFNA_DRUPAL_PACKAGE=' . ($site->drupal_package ?: 'drupal/cms'),
            '-e', 'LIFNA_ADMIN_USER=admin',
            '-e', 'LIFNA_ADMIN_PASS=' . $this->generateAdminPassword($env),
            '-e', 'LIFNA_ADMIN_EMAIL=admin@lifna.local',
            // Drupal core (`drupal/recommended-project`) is auto-installed via `drush site:install`
            // because the browser installer hits batch/session bugs with SQLite in containers.
            // Drupal CMS (`drupal/cms`) uses its interactive installer (site-type chooser),
            // so we leave AUTO_INSTALL off for that case.
            '-e', 'LIFNA_AUTO_INSTALL=' . (($site->drupal_package ?? 'drupal/cms') === 'drupal/recommended-project' ? '1' : '0'),
            '-e', 'LIFNA_INSTALL_PROFILE=standard',
        ];

        // User-defined env vars (Stripe keys, third-party API tokens, etc.) — encrypted at rest.
        foreach ($env->getEnvVarsDecrypted() as $key => $value) {
            $args[] = '-e';
            $args[] = $key . '=' . $value;
        }

        // For GitHub/GitLab imports, hand the entrypoint enough info to clone the repo.
        if (in_array($site->type, ['github', 'gitlab'], true) && $site->git_remote_url) {
            $args[] = '-e';
            $args[] = 'LIFNA_GIT_URL=' . $site->git_remote_url;
            $args[] = '-e';
            $args[] = 'LIFNA_GIT_BRANCH=' . ($env->branch ?: $site->git_default_branch);
            $token = $site->getGitTokenDecrypted();
            if ($token) {
                $args[] = '-e';
                $args[] = 'LIFNA_GIT_TOKEN=' . $token;
            }
        }

        $args[] = config('lifna.docker.runner_image');

        $result = $this->runProcess($args, timeout: 60);

        if (! $result['success']) {
            Log::error("[REAL] Failed to start container {$container}: " . $result['output']);

            return false;
        }

        $env->update([
            'server_path' => $volume,
            'url' => $this->urlFor($host),
        ]);

        // Wait for first-boot bootstrap (composer create-project + drush si)
        return $this->waitForHealthy($container, attempts: 60, sleepSeconds: 5);
    }

    public function deleteEnvironment(Environment $env): bool
    {
        $site = $env->site;
        $container = $this->containerName($site, $env);
        $volume = $this->volumeName($site, $env);

        Log::info("[REAL] Deleting environment {$container}");

        $this->dockerRm($container);
        $this->runProcess([config('lifna.docker.binary'), 'volume', 'rm', '-f', $volume], timeout: 30);

        return true;
    }

    public function deleteSite(Site $site): bool
    {
        Log::info("[REAL] Deleting site {$site->slug}");

        foreach ($site->environments()->withTrashed()->get() as $env) {
            $this->deleteEnvironment($env);
        }

        return true;
    }

    public function runDrushCommand(Environment $env, string $command): array
    {
        $container = $this->containerName($env->site, $env);
        // vendor/bin/drush is a shell wrapper — call it directly, not through `php`.
        $args = array_merge(
            [config('lifna.docker.binary'), 'exec', '-u', 'www-data', '-w', '/var/www/html', $container, 'vendor/bin/drush'],
            preg_split('/\s+/', trim($command)),
        );

        return $this->runProcess($args, timeout: 300);
    }

    public function runComposerInstall(Environment $env): array
    {
        $container = $this->containerName($env->site, $env);
        $args = [
            config('lifna.docker.binary'), 'exec',
            '-w', '/var/www/html',
            '-e', 'COMPOSER_ALLOW_SUPERUSER=1',
            $container,
            'composer', 'install', '--no-interaction', '--prefer-dist', '--optimize-autoloader',
        ];

        return $this->runProcess($args, timeout: 600);
    }

    public function runHealthCheck(Environment $env): array
    {
        $container = $this->containerName($env->site, $env);

        // Use -L (follow redirects) and accept any 2xx/3xx as a sign the web server is responding.
        // A fresh Drupal CMS site returns 302 to the installer until install completes — that's healthy.
        $http = $this->runProcess([
            config('lifna.docker.binary'), 'exec', $container,
            'curl', '-sS', '-o', '/dev/null', '-w', '%{http_code}', 'http://localhost/',
        ], timeout: 15);

        $httpStatus = (int) trim($http['output']);
        $httpOk = $httpStatus >= 200 && $httpStatus < 400;

        // drush bootstrap is informational — fails until Drupal is installed
        $drush = $this->runDrushCommand($env, 'status --field=bootstrap');
        $drushOk = $drush['success'] && stripos($drush['output'], 'Successful') !== false;

        $message = $httpOk
            ? ($drushOk
                ? "Health checks passed (HTTP {$httpStatus}, Drupal bootstrap ok)."
                : "Web server responding (HTTP {$httpStatus}). Drupal not yet installed — complete the installer in your browser.")
            : "Health check failed (HTTP {$httpStatus}).";

        return [
            'success' => $httpOk,
            'http_status' => $httpStatus,
            'drush_status' => $drushOk,
            'message' => $message,
        ];
    }

    public function fetchGitLog(Site $site, string $branch): array
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env) {
            return [];
        }

        $result = $this->gitExec($env, ['log', '--max-count=20', '--pretty=format:%H%x09%s%x09%an%x09%aI', $branch]);
        if (! $result['success']) {
            return [];
        }

        $entries = [];
        foreach (preg_split('/\r?\n/', trim($result['output'])) as $line) {
            $parts = explode("\t", $line);
            if (count($parts) < 4) {
                continue;
            }
            $entries[] = [
                'hash' => substr($parts[0], 0, 8),
                'message' => $parts[1],
                'author' => $parts[2],
                'date' => $parts[3],
            ];
        }

        return $entries;
    }

    public function createBranch(Site $site, string $branch, string $from = 'main'): bool
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env) {
            return false;
        }

        $fetch = $this->gitExec($env, ['fetch', 'origin']);
        $branchCmd = $this->gitExec($env, ['branch', $branch, "origin/{$from}"]);
        // Best-effort push; on read-only tokens this just no-ops.
        $this->gitExec($env, ['push', '--set-upstream', 'origin', $branch]);

        return $fetch['success'] && ($branchCmd['success'] || str_contains($branchCmd['output'], 'already exists'));
    }

    public function mergeBranch(Site $site, string $from, string $into): bool
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env) {
            return false;
        }

        $this->gitExec($env, ['fetch', 'origin']);
        $this->gitExec($env, ['checkout', $into]);
        $merge = $this->gitExec($env, ['merge', '--no-edit', "origin/{$from}"]);
        // Push the merge commit back to origin if we have write access.
        $this->gitExec($env, ['push', 'origin', $into]);

        return $merge['success'];
    }

    /**
     * Run a `git` command inside the environment container as the www-data user.
     * Public so DeploymentService can fetch+reset before composer install.
     */
    public function runGitCommand(Environment $env, array $args): array
    {
        return $this->gitExec($env, $args);
    }

    public function dumpDatabase(Environment $env, string $outputPath): array
    {
        $container = $this->containerName($env->site, $env);
        $dbPath = $this->resolveDatabasePath($env);
        if (! $dbPath) {
            return ['success' => false, 'output' => 'Could not resolve SQLite path for ' . $env->slug, 'exit_code' => 1];
        }

        // For SQLite we copy the .sqlite file directly. Drush's SQL dump references
        // Drupal's NOCASE_UTF8 collation which sqlite3 can't load on import.
        return $this->streamToFile([
            config('lifna.docker.binary'), 'exec', $container,
            'sh', '-c', 'gzip -c ' . escapeshellarg($dbPath),
        ], $outputPath, timeout: 600);
    }

    public function listBranches(Environment $env): array
    {
        // Fetch remotes first so we have the latest list, then list remote branches
        $this->gitExec($env, ['fetch', '--prune', 'origin']);
        $result = $this->gitExec($env, ['for-each-ref', '--format=%(refname:short)', 'refs/remotes/origin/']);

        if (! $result['success']) {
            return [];
        }

        $branches = [];
        foreach (preg_split('/\r?\n/', trim($result['output'])) as $line) {
            $line = trim($line);
            if ($line === '' || str_ends_with($line, '/HEAD')) {
                continue;
            }
            // Strip the "origin/" prefix
            $branches[] = preg_replace('|^origin/|', '', $line);
        }
        sort($branches);

        return array_values(array_unique($branches));
    }

    public function dumpFiles(Environment $env, string $outputPath): array
    {
        $container = $this->containerName($env->site, $env);

        return $this->streamToFile([
            config('lifna.docker.binary'), 'exec', $container,
            'tar', '-czf', '-', '-C', '/var/www/html/web/sites/default', 'files',
        ], $outputPath, timeout: 1200);
    }

    public function dumpCodebase(Environment $env, string $outputPath): array
    {
        $container = $this->containerName($env->site, $env);

        return $this->streamToFile([
            config('lifna.docker.binary'), 'exec', $container,
            'tar', '-czf', '-',
            '--exclude=./db',
            '--exclude=./web/sites/default/files',
            '--exclude=./.git',
            '--exclude=./vendor',
            '-C', '/var/www/html', '.',
        ], $outputPath, timeout: 1800);
    }

    public function restoreDatabase(Environment $env, string $inputPath): array
    {
        $container = $this->containerName($env->site, $env);
        if (! is_file($inputPath)) {
            return ['success' => false, 'output' => "Backup file missing: {$inputPath}", 'exit_code' => 1];
        }
        $dbPath = $this->resolveDatabasePath($env);
        if (! $dbPath) {
            return ['success' => false, 'output' => 'Could not resolve SQLite path for ' . $env->slug, 'exit_code' => 1];
        }

        $escaped = escapeshellarg($dbPath);

        return $this->streamFromFile($inputPath, [
            config('lifna.docker.binary'), 'exec', '-i', $container,
            'sh', '-c', "mkdir -p \$(dirname {$escaped}) && gunzip -c > {$escaped} && chown www-data:www-data {$escaped}",
        ], timeout: 600);
    }

    public function syncCodebase(Environment $source, Environment $target): array
    {
        $sourceContainer = $this->containerName($source->site, $source);
        $targetContainer = $this->containerName($target->site, $target);

        // Stream composer.json + composer.lock from source → target via tar.
        $args = [
            config('lifna.docker.binary'), 'exec', $sourceContainer,
            'tar', '-cf', '-', '-C', '/var/www/html', 'composer.json', 'composer.lock',
        ];
        $copy = $this->pipeBetweenContainers($args, [
            config('lifna.docker.binary'), 'exec', '-i', $targetContainer,
            'tar', '-xf', '-', '-C', '/var/www/html',
        ], timeout: 60);
        if (! $copy['success']) {
            return $copy;
        }

        // Re-assert ownership and run composer install in target
        $this->runProcess([
            config('lifna.docker.binary'), 'exec', $targetContainer,
            'chown', 'www-data:www-data', '/var/www/html/composer.json', '/var/www/html/composer.lock',
        ], timeout: 10);

        return $this->runProcess([
            config('lifna.docker.binary'), 'exec', '-u', 'www-data', '-w', '/var/www/html', $targetContainer,
            'composer', 'install', '--no-interaction', '--prefer-dist', '--optimize-autoloader',
        ], timeout: 1800);
    }

    /** Pipe one process's stdout to another's stdin (in-PHP, no shell pipe needed). */
    private function pipeBetweenContainers(array $producerArgs, array $consumerArgs, int $timeout): array
    {
        $producer = new Process($producerArgs);
        $producer->setTimeout($timeout);
        $producer->start();

        $consumer = new Process($consumerArgs);
        $consumer->setTimeout($timeout);
        $consumer->setInput($producer);

        try {
            $consumer->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => $this->sanitiseLogOutput($e->getMessage()), 'exit_code' => 1];
        }

        $producer->wait();

        $output = trim($producer->getErrorOutput() . "\n" . $consumer->getErrorOutput() . "\n" . $consumer->getOutput());
        $ok = $producer->isSuccessful() && $consumer->isSuccessful();

        return [
            'success' => $ok,
            'output' => $this->sanitiseLogOutput($output),
            'exit_code' => $consumer->getExitCode() ?? 1,
        ];
    }

    /**
     * Resolve the actual SQLite file path inside the env container by asking Drupal.
     * Falls back to common defaults if Drupal isn't bootstrapped yet.
     */
    private function resolveDatabasePath(Environment $env): ?string
    {
        $container = $this->containerName($env->site, $env);

        // Ask Drupal for the live connection's database path
        $result = $this->runProcess([
            config('lifna.docker.binary'), 'exec', '-u', 'www-data', '-w', '/var/www/html', $container,
            'vendor/bin/drush', 'php:eval',
            'echo \Drupal\Core\Database\Database::getConnection()->getConnectionOptions()["database"] ?? "";',
        ], timeout: 15);

        $path = trim($result['output']);
        if ($result['success'] && $path !== '' && str_starts_with($path, '/')) {
            return $path;
        }

        // Fresh containers: Drupal can't bootstrap yet (no DB), so check for any
        // existing SQLite file in the well-known locations. If none exists, the env
        // hasn't been written to yet — default to the path our entrypoint scaffolds.
        $defaultPath = '/var/www/html/db/drupal.sqlite';
        foreach ([
            $defaultPath,
            '/var/www/html/web/sites/default/files/.ht.sqlite',
        ] as $candidate) {
            $check = $this->runProcess([
                config('lifna.docker.binary'), 'exec', $container,
                'test', '-f', $candidate,
            ], timeout: 5);
            if ($check['success']) {
                return $candidate;
            }
        }

        // Nothing yet — assume the entrypoint default. Restore will create the file.
        Log::info("[REAL] Defaulting SQLite path to {$defaultPath} for fresh env {$env->slug}");

        return $defaultPath;
    }

    public function restoreFiles(Environment $env, string $inputPath): array
    {
        $container = $this->containerName($env->site, $env);
        if (! is_file($inputPath)) {
            return ['success' => false, 'output' => "Files archive missing: {$inputPath}", 'exit_code' => 1];
        }

        // Wipe the existing files dir, then untar the source archive in its place.
        $this->runProcess([
            config('lifna.docker.binary'), 'exec', '-u', 'www-data', $container,
            'sh', '-c', 'rm -rf /var/www/html/web/sites/default/files/* /var/www/html/web/sites/default/files/.[!.]* 2>/dev/null || true',
        ], timeout: 60);

        return $this->streamFromFile($inputPath, [
            config('lifna.docker.binary'), 'exec', '-i', '-u', 'www-data', $container,
            'tar', '-xzf', '-', '-C', '/var/www/html/web/sites/default',
        ], timeout: 1800);
    }

    /** Pipe a host file to a process's stdin and capture stdout/stderr to log. */
    private function streamFromFile(string $inputPath, array $args, int $timeout): array
    {
        $fp = fopen($inputPath, 'rb');
        if ($fp === false) {
            return ['success' => false, 'output' => "Cannot open {$inputPath}", 'exit_code' => 1];
        }

        $process = new Process($args);
        $process->setTimeout($timeout);
        $process->setInput($fp);

        try {
            $process->run();
        } catch (\Throwable $e) {
            fclose($fp);

            return ['success' => false, 'output' => $this->sanitiseLogOutput($e->getMessage()), 'exit_code' => 1];
        }
        fclose($fp);

        $output = $process->getOutput() . $process->getErrorOutput();

        return [
            'success' => $process->isSuccessful(),
            'output' => $this->sanitiseLogOutput($output),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }

    /**
     * Run a process and stream its stdout into $outputPath. stderr is captured separately.
     */
    private function streamToFile(array $args, string $outputPath, int $timeout): array
    {
        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $fp = fopen($outputPath, 'wb');
        if ($fp === false) {
            return ['success' => false, 'output' => "Cannot open {$outputPath} for writing", 'exit_code' => 1];
        }

        $process = new Process($args);
        $process->setTimeout($timeout);

        $stderr = '';
        try {
            $process->run(function ($type, $buffer) use ($fp, &$stderr) {
                if ($type === Process::OUT) {
                    fwrite($fp, $buffer);
                } else {
                    $stderr .= $buffer;
                }
            });
        } catch (\Throwable $e) {
            fclose($fp);

            return ['success' => false, 'output' => $this->sanitiseLogOutput($e->getMessage()), 'exit_code' => 1];
        }
        fclose($fp);

        return [
            'success' => $process->isSuccessful(),
            'output' => $this->sanitiseLogOutput($stderr),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }

    private function gitExec(Environment $env, array $args): array
    {
        $container = $this->containerName($env->site, $env);
        $cmd = array_merge(
            [config('lifna.docker.binary'), 'exec', '-u', 'www-data', '-w', '/var/www/html', $container, 'git'],
            $args,
        );

        return $this->runProcess($cmd, timeout: 120);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function containerName(Site $site, Environment $env): string
    {
        return 'lifna-' . $site->slug . '-' . $env->slug;
    }

    private function volumeName(Site $site, Environment $env): string
    {
        return 'lifna-' . $site->slug . '-' . $env->slug . '-data';
    }

    private function hostnameFor(Site $site, Environment $env): string
    {
        $domain = config('lifna.domain');

        return match ($env->type) {
            'production' => $site->slug . '.' . $domain,
            'development' => 'develop.' . $site->slug . '.' . $domain,
            default => $env->slug . '.' . $site->slug . '.' . $domain,
        };
    }

    private function urlFor(string $host): string
    {
        $isLocal = str_ends_with(config('lifna.domain'), '.test');
        $scheme = $isLocal ? 'http' : 'https';
        $port = $isLocal ? ':' . config('lifna.local_port') : '';

        return "{$scheme}://{$host}{$port}";
    }

    private function generateAdminPassword(Environment $env): string
    {
        // Stable per-environment seed so re-runs match. Stored only in the container env.
        return substr(sha1('lifna-admin:' . $env->id . ':' . config('app.key')), 0, 16);
    }

    private function ensureNetwork(): void
    {
        $network = config('lifna.docker.network');
        $check = $this->runProcess([config('lifna.docker.binary'), 'network', 'inspect', $network], timeout: 5);
        if ($check['success']) {
            return;
        }
        $this->runProcess([config('lifna.docker.binary'), 'network', 'create', $network], timeout: 10);
    }

    private function ensureVolume(string $name): void
    {
        $check = $this->runProcess([config('lifna.docker.binary'), 'volume', 'inspect', $name], timeout: 5);
        if ($check['success']) {
            return;
        }
        $this->runProcess([config('lifna.docker.binary'), 'volume', 'create', $name], timeout: 10);
    }

    private function dockerRm(string $container): void
    {
        $this->runProcess([config('lifna.docker.binary'), 'rm', '-f', $container], timeout: 30);
    }

    private function waitForHealthy(string $container, int $attempts, int $sleepSeconds): bool
    {
        for ($i = 1; $i <= $attempts; $i++) {
            $status = $this->runProcess([
                config('lifna.docker.binary'), 'inspect',
                '--format', '{{.State.Health.Status}}',
                $container,
            ], timeout: 5);

            $value = trim($status['output']);
            if ($value === 'healthy') {
                Log::info("[REAL] Container {$container} healthy after {$i} attempts.");

                return true;
            }
            if ($value === 'unhealthy') {
                Log::warning("[REAL] Container {$container} reported unhealthy.");

                return false;
            }
            sleep($sleepSeconds);
        }

        Log::warning("[REAL] Container {$container} did not become healthy in time.");

        return false;
    }

    private function runProcess(array $args, int $timeout = 60): array
    {
        $process = new Process($args);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'output' => $this->sanitiseLogOutput($e->getMessage()),
                'exit_code' => 1,
            ];
        }

        $output = $process->getOutput() . $process->getErrorOutput();

        return [
            'success' => $process->isSuccessful(),
            'output' => $this->sanitiseLogOutput($output),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }
}
