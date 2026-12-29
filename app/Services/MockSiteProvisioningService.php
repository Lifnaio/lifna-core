<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;
use App\Services\Demo\DemoLogs;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\Log;

/**
 * Mock provisioning service for local development.
 * All operations simulate success with realistic delays.
 * Replace with RealSiteProvisioningService for Hetzner deployment.
 */
class MockSiteProvisioningService extends SiteProvisioningService
{
    public function provisionSite(Site $site): bool
    {
        Log::info("[MOCK] Provisioning site: {$site->slug}");

        // Simulate directory creation
        $repoPath = config('lifna.git_repo_path') . '/' . $site->slug;
        if (! is_dir($repoPath)) {
            @mkdir($repoPath, 0755, true);
        }

        return true;
    }

    public function createEnvironment(Site $site, Environment $env): bool
    {
        Log::info("[MOCK] Creating environment: {$env->name} for {$site->slug}");

        // A demo shows the journey a customer gets: the site lands on the server they picked, then waits for the Drupal installer.
        if (DemoMode::enabled() && $env->server_id === null && $site->server_id !== null) {
            $env->update(['server_id' => $env->type === 'production' ? $site->server_id : ($site->staging_server_id ?? $site->server_id)]);
        }

        $path = config('lifna.sites_path') . '/' . $site->slug . '/' . $env->slug;
        @mkdir($path, 0755, true);

        // Mirror real provisioner: write a fake lifna.settings.php so devs can
        // verify Redis/email config changes are wired without running docker.
        $settingsDir = $path . '/web/sites/default';
        @mkdir($settingsDir, 0755, true);
        @file_put_contents(
            $settingsDir . '/lifna.settings.php',
            app(SiteSettingsGenerator::class)->generate($env),
        );

        if ($site->redis_enabled) {
            Log::info("[MOCK] Would start Redis sidecar lifna-{$site->slug}-redis");
        }

        return true;
    }

    public function resumeEnvironment(Site $site, Environment $env): array
    {
        Log::info("[MOCK] Resuming environment: {$env->name} for {$site->slug}");

        return ['success' => true, 'output' => '[MOCK] environment resumed', 'exit_code' => 0];
    }

    public function pauseEnvironment(Environment $env): array
    {
        Log::info("[MOCK] Pausing environment: {$env->name}");

        return ['success' => true, 'output' => '[MOCK] environment paused', 'exit_code' => 0];
    }

    public function deleteEnvironment(Environment $env): bool
    {
        Log::info("[MOCK] Deleting environment: {$env->name}");

        return true;
    }

    public function deleteSite(Site $site): bool
    {
        Log::info("[MOCK] Deleting site: {$site->slug}");

        return true;
    }

    public function secureRedisSidecar(Site $site): array
    {
        if ($site->redis_enabled) {
            $site->ensureRedisPassword();
        }

        return ['success' => true, 'output' => '[MOCK] Redis sidecar secured', 'exit_code' => 0];
    }

    public function runDrushCommand(Environment $env, string $command): array
    {
        Log::info("[MOCK] drush {$command} on {$env->name}");
        if (DemoMode::enabled() && str_starts_with($command, 'watchdog:show')) {
            return ['success' => true, 'output' => DemoLogs::watchdog($env), 'exit_code' => 0];
        }
        if (DemoMode::enabled()) {
            return DemoLogs::command("drush {$command}");
        }

        return [
            'success' => true,
            'output' => "[MOCK] drush {$command} completed successfully.\n",
            'exit_code' => 0,
        ];
    }

    public function runComposerInstall(Environment $env): array
    {
        Log::info("[MOCK] composer install on {$env->name}");
        if (DemoMode::enabled()) {
            return DemoLogs::command('composer install');
        }

        return [
            'success' => true,
            'output' => "[MOCK] composer install completed.\nGenerated optimized autoload files.\n",
            'exit_code' => 0,
        ];
    }

    public function prepareRuntimeConfig(Environment $env): array
    {
        Log::info("[MOCK] prepare runtime config on {$env->name}");

        return [
            'success' => true,
            'output' => "[MOCK] runtime config prepared.\n",
            'exit_code' => 0,
        ];
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function repairRuntimeConfig(Environment $env): array
    {
        Log::info("[MOCK] repair runtime config on {$env->name}");

        $site = $env->site;
        if (! $site instanceof Site) {
            return [
                'success' => false,
                'output' => "Environment has no site.\n",
                'exit_code' => 1,
            ];
        }

        $basePath = config('lifna.sites_path');
        $path = (is_string($basePath) ? $basePath : '') . '/' . $site->slug . '/' . $env->slug;
        $settingsDir = $path . '/web/sites/default';
        @mkdir($settingsDir, 0755, true);
        @file_put_contents(
            $settingsDir . '/lifna.settings.php',
            app(SiteSettingsGenerator::class)->generate($env),
        );

        return [
            'success' => true,
            'output' => "[MOCK] runtime config repaired.\n",
            'exit_code' => 0,
        ];
    }

    public function collectDependencyInventory(Environment $env): array
    {
        Log::info("[MOCK] dependency inventory on {$env->name}");

        return ['success' => true, 'output' => (string) json_encode([
            'php' => ($env->php_version ?: '8.4') . '.0',
            'drupal' => '11.3.0',
            'node' => '22.12.0',
            'database' => '11.8.3-MariaDB',
            'lockfiles' => base64_encode((string) gzencode('{}')),
        ]), 'exit_code' => 0, 'error_output' => ''];
    }

    public function runComposerAudit(Environment $env): array
    {
        Log::info("[MOCK] composer audit on {$env->name}");

        return ['success' => true, 'output' => '{"advisories":[]}', 'exit_code' => 0, 'error_output' => ''];
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function runBuildCommand(Environment $env, string $command): array
    {
        Log::info("[MOCK] build command on {$env->name}: {$command}");
        if (DemoMode::enabled()) {
            return DemoLogs::command($command);
        }

        return [
            'success' => true,
            'output' => "[MOCK] build command completed: {$command}\n",
            'exit_code' => 0,
        ];
    }

    public function runDeployCommand(Environment $env, string $command): array
    {
        Log::info("[MOCK] deploy command on {$env->name}: {$command}");
        if (DemoMode::enabled()) {
            return DemoLogs::command($command);
        }

        return [
            'success' => true,
            'output' => "[MOCK] deploy command completed: {$command}\n",
            'exit_code' => 0,
        ];
    }

    public function runUsageCommand(Environment $env, array $argv): array
    {
        return ['success' => true, 'output' => DemoMode::enabled() ? DemoLogs::webServer($env, $argv) : '', 'exit_code' => 0];
    }

    public function syncWorkers(Environment $env, bool $restart = false): array
    {
        $count = $env->status === 'paused' ? 0 : (int) $env->workers()->where('enabled', true)->where('type', '!=', 'schedule')->sum('processes');
        Log::info("[MOCK] syncing {$count} worker processes on {$env->name}" . ($restart ? ' (restart)' : ''));

        return ['success' => true, 'output' => "[MOCK] {$count} worker processes running", 'exit_code' => 0];
    }

    public function removeWorkers(Environment $env): array
    {
        return ['success' => true, 'output' => '[MOCK] workers removed', 'exit_code' => 0];
    }

    public function supportsWorkers(Environment $env): bool
    {
        return true;
    }

    public function workerLogs(Environment $env, EnvironmentWorker $worker, int $lines = 200): array
    {
        if (! $worker->enabled || $env->status === 'paused') {
            return ['success' => true, 'output' => ''];
        }
        $start = now()->subMinutes(3);
        $output = ['[MOCK] Simulated output.'];
        foreach (range(0, 5) as $i) {
            $at = $start->copy()->addSeconds($i * 30)->format('H:i:s');
            $output[] = "{$at} > {$worker->commandLine()}";
            $output[] = "{$at} [notice] Processed " . (($i * 7) % 5 + 1) . ' items.';
        }

        return ['success' => true, 'output' => implode("\n", array_slice($output, -$lines))];
    }

    public function workerStatuses(Environment $env): array
    {
        if ($env->status === 'paused') {
            return [];
        }

        $statuses = [];
        foreach ($env->workers()->where('enabled', true)->where('type', '!=', 'schedule')->get() as $worker) {
            $statuses[$worker->id] = array_fill(1, $worker->processes, 'running');
        }

        return $statuses;
    }

    public function runtimePhpVersion(Environment $env): ?string
    {
        return substr_count($env->php_version, '.') === 1 ? $env->php_version . '.0' : $env->php_version;
    }

    /**
     * @param  array<string, string>  $packageVersions
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function updateComposerConstraints(Environment $env, array $packageVersions): array
    {
        $constraints = [];
        foreach ($packageVersions as $package => $version) {
            $constraints[] = "{$package}:{$version}";
        }

        Log::info('[MOCK] composer require --no-update ' . implode(' ', $constraints) . " on {$env->name}");

        return [
            'success' => true,
            'output' => '[MOCK] composer constraints updated: ' . implode(' ', $constraints) . "\n",
            'exit_code' => 0,
        ];
    }

    public function runComposerUpdate(Environment $env, array $packages): array
    {
        Log::info('[MOCK] composer update ' . implode(' ', $packages) . " on {$env->name}");

        return [
            'success' => true,
            'output' => '[MOCK] composer update ' . implode(' ', $packages) . " completed.\n",
            'exit_code' => 0,
        ];
    }

    public function runHealthCheck(Environment $env): array
    {
        Log::info("[MOCK] Health check on {$env->name}");

        return [
            'success' => true,
            'http_status' => 200,
            'drush_status' => true,
            'message' => 'Health checks passed (mock).',
        ];
    }

    public function browserInstallPending(Environment $env): bool
    {
        return DemoMode::enabled() && $env->isProduction() && $env->status === 'active' && $env->drupal_installed_at === null && $env->last_deploy_at === null;
    }

    public function clearInstallPendingMarker(Environment $env): void
    {
        Log::info("[MOCK] Clearing install marker on {$env->name}");
    }

    public function restartBrowserInstall(Environment $env): array
    {
        if (! $this->browserInstallPending($env)) {
            return ['success' => false, 'message' => "Drupal is already installed on {$env->name}."];
        }

        Log::info("[MOCK] Restarting browser install on {$env->name}");

        return ['success' => true, 'message' => "Installer reset on {$env->name}."];
    }

    public function availableDrupalUpdates(Site $site, string $policy): array
    {
        $security = [[
            'package_name' => 'drupal/core-recommended',
            'current_version' => '11.3.8',
            'new_version' => '11.3.9',
            'package_type' => 'core',
            'is_security_update' => true,
            'advisory_url' => 'https://www.drupal.org/security',
            'selected' => true,
        ]];

        $stable = [[
            'package_name' => 'drupal/pathauto',
            'current_version' => '8.x-1.14',
            'new_version' => '8.x-1.15',
            'package_type' => 'module',
            'is_security_update' => false,
            'advisory_url' => null,
            'selected' => true,
        ]];

        $major = [[
            'package_name' => 'drupal/editoria11y',
            'current_version' => '2.2.22',
            'new_version' => '3.0.2',
            'package_type' => 'module',
            'is_security_update' => false,
            'advisory_url' => null,
            'selected' => true,
        ]];

        return match ($policy) {
            'stable', 'rc' => array_merge($security, $stable),
            'major' => array_merge($security, $stable, $major),
            default => $security,
        };
    }

    public function fetchGitLog(Site $site, string $branch): array
    {
        return [
            [
                'hash' => substr(md5($site->slug . $branch), 0, 8),
                'message' => 'Initial commit',
                'author' => 'Lifna System',
                'date' => now()->toDateTimeString(),
            ],
        ];
    }

    public function createBranch(Site $site, string $branch, string $from = 'main'): bool
    {
        Log::info("[MOCK] Creating branch {$branch} from {$from} on {$site->slug}");

        return true;
    }

    public function mergeBranch(Site $site, string $from, string $into): bool
    {
        Log::info("[MOCK] Merging {$from} into {$into} on {$site->slug}");

        return true;
    }

    public function scrubGitCredentials(Environment $env, bool $recreate = false): array
    {
        Log::info("[MOCK] Scrubbing git credentials for {$env->slug}");

        return ['success' => true, 'token_in_container_env' => false, 'recreated' => false, 'output' => '[MOCK] scrubbed'];
    }

    public function connectRepository(Environment $env): array
    {
        $site = $env->site;
        Log::info("[MOCK] Connecting {$env->slug} to " . ($site instanceof Site ? $site->git_remote_url : 'nothing'));

        return ['success' => true, 'output' => '[MOCK] connected', 'branches' => []];
    }

    public function finishRepositoryConnection(Environment $env, bool $rollBack): array
    {
        Log::info('[MOCK] ' . ($rollBack ? 'Rolled back' : 'Kept') . " the repository connection of {$env->slug}");

        return ['success' => true, 'output' => $rollBack ? '[MOCK] rolled back' : '[MOCK] kept'];
    }

    public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
    {
        Log::info("[MOCK] Checking runner image for {$env->slug}");

        return ['success' => true, 'stale' => false, 'recreated' => false, 'output' => '[MOCK] current'];
    }

    public function runGitCommand(Environment $env, array $args): array
    {
        Log::info('[MOCK] git ' . implode(' ', $args));

        if (DemoMode::enabled() && ($output = DemoLogs::git($env, $args)) !== null) {
            return ['success' => true, 'output' => $output, 'exit_code' => 0];
        }

        if ($args === ['branch', '--show-current']) {
            return ['success' => true, 'output' => $env->branch, 'exit_code' => 0];
        }

        if ($args === ['status', '--short']) {
            return ['success' => true, 'output' => " M composer.lock\n", 'exit_code' => 0];
        }

        if ($args === ['diff', '--cached', '--name-status'] || (($args[0] ?? null) === 'diff' && ($args[1] ?? null) === '--name-status')) {
            return ['success' => true, 'output' => "M\tcomposer.lock\n", 'exit_code' => 0];
        }

        return ['success' => true, 'output' => '[MOCK] git ' . implode(' ', $args), 'exit_code' => 0];
    }

    public function dumpDatabase(Environment $env, string $outputPath): array
    {
        @mkdir(dirname($outputPath), 0755, true);
        file_put_contents($outputPath, gzencode("-- [MOCK BACKUP] DB dump for {$env->site->slug}/{$env->slug}\n"));

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    public function resolveSqliteDatabasePath(Environment $env): array
    {
        return [
            'success' => true,
            'path' => '/var/www/html/db/drupal.sqlite',
            'output' => '',
            'exit_code' => 0,
        ];
    }

    public function dumpFiles(Environment $env, string $outputPath): array
    {
        @mkdir(dirname($outputPath), 0755, true);
        // A real archive with one empty folder, so a mock backup passes the same checks as a real one.
        $header = str_pad('files/', 100, "\0") . "0000755\0" . "0000000\0" . "0000000\0" . "00000000000\0" . "00000000000\0" . '        ' . '5' . str_repeat("\0", 100) . "ustar\0" . '00';
        $header = str_pad($header, 512, "\0");
        $header = substr_replace($header, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($header)))), 148, 8);
        file_put_contents($outputPath, gzencode($header . str_repeat("\0", 1024)));

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    public function restoreDatabase(Environment $env, string $inputPath): array
    {
        Log::info("[MOCK] Restoring DB to {$env->slug} from {$inputPath}");

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    public function restoreFiles(Environment $env, string $inputPath): array
    {
        Log::info("[MOCK] Restoring files to {$env->slug} from {$inputPath}");

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    public function runSqlOnDrupalDb(Environment $env, string $sql): array
    {
        $preview = strlen($sql) > 80 ? substr($sql, 0, 80) . '...' : $sql;
        Log::info("[MOCK] SQL on {$env->slug}: {$preview}");

        return ['success' => true, 'output' => '[MOCK] executed ' . substr_count($sql, ';') . " statement(s).\n", 'exit_code' => 0];
    }

    public function activateRelease(Environment $env, string $archivePath): array
    {
        Log::info("[MOCK] Activating release archive on {$env->name}");

        return ['success' => true, 'output' => "[MOCK] Release activated.\n", 'exit_code' => 0];
    }

    public function syncCodebase(Environment $source, Environment $target): array
    {
        Log::info("[MOCK] Syncing codebase {$source->slug} → {$target->slug}");

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    public function listBranches(Environment $env): array
    {
        return ['main', 'develop'];
    }

    public function dumpCodebase(Environment $env, string $outputPath): array
    {
        @mkdir(dirname($outputPath), 0755, true);
        $siteSlug = $env->site instanceof Site ? $env->site->slug : 'unknown-site';
        file_put_contents($outputPath, "[MOCK CODE EXPORT] {$siteSlug}/{$env->slug}");

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    public function streamExportComponent(Environment $env, string $type, callable $consumer): array
    {
        $consumer("[MOCK {$type} EXPORT] {$env->site->slug}/{$env->slug}");

        return ['success' => true, 'output' => '', 'exit_code' => 0];
    }
}
