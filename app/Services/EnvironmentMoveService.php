<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\MoveSupersededException;
use App\Exceptions\ServerExecutionUnavailableException;
use App\Jobs\MoveEnvironmentJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Infrastructure\PodDns;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Moves one environment from one Pod to another with its database and files: a backup on the
 * source is restored into a fresh copy on the target, and the source copy is only removed once
 * the target is healthy. Any failure after the switch puts the environment back on the source.
 */
class EnvironmentMoveService
{
    private const string MAINTENANCE_ON = 'state:set system.maintenance_mode 1 --input-format=integer';

    private const int CERTIFICATE_RETRIES = 2;

    private const int CERTIFICATE_WAIT_SECONDS = 20;

    private const string MAINTENANCE_OFF = 'state:set system.maintenance_mode 0 --input-format=integer';

    public function __construct(
        private readonly PodSiteProvisioningService $pods,
        private readonly PodBackupService $podBackups,
        private readonly BackupService $backups,
        private readonly EnvironmentCommandService $commands,
        private readonly BuildCommandRunner $siteBuildCommands,
        private readonly CdnPurgeService $cdn,
        private readonly PodDns $dns,
        private readonly ActionRecorder $recorder,
        private readonly OperationHeartbeat $heartbeat,
    ) {}

    /**
     * Why the environment can't move to this server, or null when it can. $force lets it onto a
     * Pod whose role doesn't match; $runningAction is the move's own action, once it has one.
     */
    public function refusal(Environment $env, Server $target, bool $force = false, ?Action $runningAction = null): ?string
    {
        return $this->environmentRefusal($env, $runningAction) ?? $this->targetRefusal($env, $target, $force);
    }

    /** Why the environment can't move anywhere right now, or null when some Pod could take it. */
    public function environmentRefusal(Environment $env, ?Action $runningAction = null): ?string
    {
        $site = $env->site;
        $source = $env->server;
        if (! $site instanceof Site) {
            return 'This environment has no site.';
        }
        if (! config('lifna.pod.enabled')) {
            return 'The Pod protocol is turned off.';
        }
        if (! $source instanceof Server || $source->isLocal()) {
            return 'Only environments running on a Pod can be moved.';
        }
        if ($source->isRevoked() || ! in_array($source->status, ['active', 'degraded'], true)) {
            return "{$source->name} is {$source->statusLabel()}, so its data can't be copied off it.";
        }
        if (blank($site->git_remote_url)) {
            return 'Only sites deployed from a git repository can move: backups carry the database and files, not code written on the server.';
        }
        if (($unsupported = $this->pods->unsupportedSiteReason($site)) !== null) {
            return $unsupported;
        }
        if (! $source->hasCapabilities([PodBackupService::BACKUP_CAPABILITY, PodSiteProvisioningService::EXEC])) {
            return "{$source->name} runs an agent too old to back the environment up. Update it first.";
        }
        if (($problem = $this->podBackups->configurationProblem()) !== null) {
            return $problem;
        }
        if ($this->isMoving($env, $runningAction)) {
            return "{$env->name} is already being moved.";
        }
        if ($env->status !== 'active') {
            return "{$env->name} is {$env->status}. Wait until it is active.";
        }

        return null;
    }

    private function targetRefusal(Environment $env, Server $target, bool $force): ?string
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return 'This environment has no site.';
        }
        if ($env->server_id === $target->id) {
            return "{$env->name} already runs on {$target->name}.";
        }
        if ($target->isLocal()) {
            return 'Environments can only move to a Pod.';
        }
        if (! $target->canHostNewSites()) {
            return "{$target->name} isn't ready to host sites.";
        }
        // A pooled site may follow its owner onto a server that became theirs; it never lands on anyone else's.
        if ($site->isDedicated() ? ! $target->isCustomerOwned() || ! $target->acceptsSite($site) : $target->isCustomerOwned() && ! $target->acceptsSite($site)) {
            return $site->isDedicated()
                ? "{$site->name} runs on its owner's own server, so it can only move to another server they own."
                : "{$target->name} is a customer's own server.";
        }
        $required = [...$this->pods->requiredCapabilitiesFor($site), PodBackupService::RESTORE_CAPABILITY, PodSiteProvisioningService::EXEC];
        if (! $target->hasCapabilities($required)) {
            return "{$target->name} needs an agent update to take this environment.";
        }
        if (! $force && ! $target->isCustomerOwned() && ! in_array($target->pool, $this->poolsFor($env), true)) {
            return "{$target->name} is for " . strtolower($target->roleLabel()) . ', not ' . ($env->isProduction() ? 'production.' : 'test environments.');
        }

        return null;
    }

    /** @return Collection<int, Server> */
    public function eligibleTargets(Environment $env): Collection
    {
        if ($this->environmentRefusal($env) !== null) {
            return collect();
        }

        return Server::where('provider', '!=', 'local')
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->where('id', '!=', $env->server_id)
            ->orderBy('name')
            ->get()
            ->filter(fn (Server $server): bool => $this->targetRefusal($env, $server, false) === null)
            ->values();
    }

    /**
     * For operators: where each of the site's environments runs and where it could move.
     *
     * @return Collection<int, array{environment: Environment, server: Server|null, targets: Collection<int, Server>, moving: bool, refusal: string|null}>
     */
    public function hostingOverview(Site $site): Collection
    {
        return Environment::where('site_id', $site->id)->with(['server', 'site'])->orderByDesc('is_primary')->orderBy('name')->get()
            ->map(function (Environment $env): array {
                $server = $env->server;
                $onPod = $server instanceof Server && ! $server->isLocal();
                $targets = $onPod ? $this->eligibleTargets($env) : collect();
                $moving = $this->isMoving($env);

                return [
                    'environment' => $env,
                    'server' => $server,
                    'targets' => $targets,
                    'moving' => $moving,
                    'refusal' => $onPod && ! $moving && $targets->isEmpty() ? ($this->environmentRefusal($env) ?? 'No other Pod can take it right now.') : null,
                ];
            });
    }

    public function isMoving(Environment $env, ?Action $except = null): bool
    {
        return $env->actions()->where('type', 'move')->whereIn('status', ['pending', 'running'])
            ->when($except instanceof Action, fn ($q) => $q->where('id', '!=', $except?->id))
            ->exists();
    }

    public function queue(Environment $env, Server $target, ?User $user, bool $force = false): Action
    {
        if (($refusal = $this->refusal($env, $target, $force)) !== null) {
            throw new RuntimeException($refusal);
        }
        $source = $env->server;
        $site = $env->site;
        $action = $this->recorder->start('move', $site instanceof Site ? $site : null, $env, $user, "Move {$env->name} from {$source?->name} to {$target->name}");
        $action->update(['status' => 'pending', 'message' => 'Move queued.', 'metadata' => ['source_server_id' => $source?->id, 'target_server_id' => $target->id]]);

        MoveEnvironmentJob::dispatch($env, $target, $action->id, $force)->onQueue('provisioning');

        return $action;
    }

    public function move(Environment $env, Server $target, ?Action $action = null, bool $force = false): bool
    {
        $env->refresh();
        $site = $env->site instanceof Site ? $env->site : null;
        $action ??= $this->recorder->start('move', $site, $env, null, "Move {$env->name} to {$target->name}");
        $action->update(['status' => 'running', 'started_at' => $action->started_at ?? now()]);

        return $this->heartbeat->during($action, fn (): bool => $this->perform($env, $target, $action, $force));
    }

    private function perform(Environment $env, Server $target, Action $action, bool $force): bool
    {
        $site = $env->site instanceof Site ? $env->site : null;
        $source = $env->server;

        $refusal = $this->refusal($env, $target, $force, $action);
        if ($refusal !== null || ! $site instanceof Site || ! $source instanceof Server) {
            $action->fail('Move refused: ' . ($refusal ?? 'the environment has no site or server.'));

            return false;
        }

        $host = (string) parse_url((string) $env->url, PHP_URL_HOST);
        $state = [
            'phase' => 'preparing',
            'source_server_id' => $source->id,
            'target_server_id' => $target->id,
            'original' => $env->only(['server_path', 'url', 'drupal_docroot']),
            'maintenance' => false,
        ];
        $this->remember($action, $state);
        $env->update(['status' => 'syncing', 'health_message' => "Moving to {$target->name}..."]);

        try {
            $this->step($action, 5, "Checking the code {$env->name} runs on {$source->name}...");
            $commit = $this->runningCommit($env);

            $state['maintenance'] = $this->setMaintenance($env, true, $action);
            $this->remember($action, $state);

            $this->step($action, 15, "Backing up {$env->name} on {$source->name}...");
            // The new server checks the archive's hash, decrypts and unpacks it before restoring, so the
            // check here waits until visitors are back rather than holding the site in maintenance mode.
            $backup = $this->backups->createPreSyncBackup($site, $env, verify: false);
            if ($backup->status !== 'complete') {
                throw new RuntimeException('The backup failed: ' . ($backup->notes ?: 'unknown error'));
            }
            $backup->update(['notes' => "Taken before moving {$env->name} from {$source->name} to {$target->name}."]);
            $state['backup_id'] = $backup->id;
        } catch (MoveSupersededException) {
            return false;
        } catch (\Throwable $e) {
            $this->abandonBeforeSwitch($env, $source, $action, $state, $e->getMessage());

            return false;
        }

        try {
            $state['phase'] = 'switched';
            $this->remember($action, $state);
            $this->step($action, 30, "Creating {$env->name} on {$target->name}...");
            $env->update(['server_id' => $target->id, 'server_path' => null]);
            $env->setRelation('server', $target);
            if (! $this->pods->createEnvironment($site, $env)) {
                throw new RuntimeException('Creating it on the new server failed: ' . $env->fresh()?->health_message);
            }
            $env->update(['status' => 'syncing', 'health_message' => "Moving to {$target->name}..."]);

            $this->step($action, 50, "Checking out {$commit} and running build commands...");
            $this->prepareCode($env, $commit, $action);

            $this->step($action, 70, "Restoring the database and files from backup #{$backup->id}...");
            $this->podBackups->restore($backup, $env);

            $this->step($action, 85, 'Rebuilding caches and checking health...');
            if ($state['maintenance']) {
                $this->setMaintenance($env, false, $action);
            }
            $this->pods->runDrushCommand($env, 'cache:rebuild');
            $health = $this->pods->runHealthCheck($env);
            if (! $health['success']) {
                throw new RuntimeException($this->text($health['message']));
            }
            $this->syncWorkers($env, $action);
            $this->ensureCertificate($site, $env, $target, $action);
            $purge = $this->cdn->purgeAfterProductionChange($env);
            if ($purge['attempted']) {
                $action->appendLog($purge['message']);
            }
        } catch (MoveSupersededException) {
            return false;
        } catch (\Throwable $e) {
            $this->rollBack($env, $action, $state, $e->getMessage());

            return false;
        }

        // The old copy is the only one left if this move was closed and rolled back meanwhile.
        if (! $action->fresh()?->isRunning()) {
            return false;
        }
        $state['phase'] = 'cleanup';
        $this->remember($action, $state);
        $env->update([
            'status' => 'active',
            'health_ok' => true,
            'health_message' => "Moved from {$source->name} to {$target->name}. Backup #{$backup->id} holds the data as it was before the move.",
        ]);

        $action->appendLog("Checking backup #{$backup->id} can be read back from storage...");
        $warning = $this->archiveFault($backup, $source);
        if (! $action->fresh()?->isRunning()) {
            return true;
        }
        if ($warning === null) {
            $action->progress(95, "Removing the old copy from {$source->name}...");
            $warning = $this->removeCopy($env, $source, $host);
        }
        $state['phase'] = 'done';
        $this->remember($action, $state);
        Log::info('[POD] Environment moved', ['environment' => $env->id, 'from' => $source->slug, 'to' => $target->slug, 'backup' => $backup->id]);
        $action->succeed("Moved {$env->name} from {$source->name} to {$target->name}." . ($warning !== null ? ' ' . $warning : ''));

        return true;
    }

    /** Why the old copy has to stay: the backup the move was made from is the only other copy of the data as it was. */
    private function archiveFault(Backup $backup, Server $source): ?string
    {
        try {
            $this->backups->verifyBackupIntegrity($backup->refresh());

            return null;
        } catch (\Throwable $e) {
            Log::error('[POD] Backup taken for a move failed its check', ['backup' => $backup->id, 'error' => $e->getMessage()]);

            return "Backup #{$backup->id} did not pass its check, so the old copy on {$source->name} was kept. Take a new backup before removing it.";
        }
    }

    /** A step of an attempt that was closed meanwhile must not run, and must not mark the action running again. */
    private function step(Action $action, int $percent, string $message): void
    {
        if (! $action->fresh()?->isRunning()) {
            throw new MoveSupersededException('The move was closed while this attempt was still running.');
        }
        $action->progress($percent, $message);
    }

    /** Called when the job dies without finishing, e.g. a worker timeout: puts things back the way the phase allows. */
    public function recover(Environment $env, Action $action, string $reason): void
    {
        $action->refresh();
        if (! $action->isRunning()) {
            return;
        }
        $state = $action->metadata ?? [];
        $source = $this->serverFrom($state['source_server_id'] ?? null);
        $phase = $state['phase'] ?? null;
        if ($phase === 'switched') {
            $this->rollBack($env, $action, $state, $reason);
        } elseif (in_array($phase, ['cleanup', 'done'], true)) {
            $action->fail("Moved, but removing the old copy from {$source?->name} did not finish: {$reason}");
        } elseif ($source instanceof Server) {
            $this->abandonBeforeSwitch($env, $source, $action, $state, $reason);
        } else {
            $action->fail($reason);
        }
    }

    /** @return list<string> */
    private function poolsFor(Environment $env): array
    {
        return $env->isProduction() ? ['production', 'shared'] : ['preview', 'shared'];
    }

    /** The commit the source runs, refusing when its checkout has changes the new copy would lose. */
    private function runningCommit(Environment $env): string
    {
        $head = $this->pods->runGitCommand($env, ['rev-parse', 'HEAD']);
        $commit = trim($this->text($head['output']));
        if (! $head['success'] || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            throw new RuntimeException('Could not read the commit it runs: ' . trim($this->text($head['output'])));
        }

        $status = $this->pods->runGitCommand($env, ['status', '--porcelain', '--untracked-files=no']);
        if (! $status['success']) {
            throw new RuntimeException('Could not check its checkout for changes: ' . trim($this->text($status['output'])));
        }
        // Lifna rewrites settings.php under sites/default itself, and composer's Drupal scaffolding rewrites the
        // example files beside it to match the installed core, so both come back on the new copy.
        $changed = collect(preg_split('/\R/', rtrim($this->text($status['output']))) ?: [])
            ->map(fn (string $line): string => trim(substr($line, 3)))
            ->filter(fn (string $path): bool => $path !== '' && ! str_contains($path, 'sites/default/')
                && preg_match('#(^|/)sites/(example\.[^/]+|development\.services\.yml)$#', $path) !== 1)
            ->values();
        if ($changed->isNotEmpty()) {
            throw new RuntimeException('Its checkout has changes that are not committed, which a move would lose: ' . $changed->take(5)->implode(', ') . '. Commit or discard them first.');
        }

        return $commit;
    }

    private function prepareCode(Environment $env, string $commit, Action $action): void
    {
        $head = $this->pods->runGitCommand($env, ['rev-parse', 'HEAD']);
        $moved = ! $head['success'] || trim($this->text($head['output'])) !== $commit;
        if ($moved) {
            $reset = $this->pods->runGitCommand($env, ['reset', '--hard', $commit]);
            if (! $reset['success']) {
                throw new RuntimeException("Could not check out {$commit}: " . trim($this->text($reset['output'])));
            }
        }

        $log = fn (string $line) => $action->appendLog($line);
        if ($env->hasCustomBuildCommands()) {
            $build = $this->commands->runBuild($env, $log);
            if (! $build['success']) {
                throw new RuntimeException((string) $build['reason']);
            }
        } elseif ($moved) {
            // The Pod installs dependencies for the branch head it cloned; a different commit needs its own.
            $install = $this->pods->runComposerInstall($env);
            if (! $install['success']) {
                throw new RuntimeException('composer install failed: ' . substr(trim($this->text($install['output'])), -500));
            }
        }
        $siteBuild = $this->siteBuildCommands->runForEnvironment($env, $log);
        if (! $siteBuild['success']) {
            throw new RuntimeException((string) $siteBuild['reason']);
        }
    }

    /** Best effort: a site whose Drupal won't bootstrap has nothing to protect, and a move must not stop on it. */
    private function setMaintenance(Environment $env, bool $on, Action $action): bool
    {
        try {
            if ($on) {
                $bootstrap = $this->pods->runDrushCommand($env, 'status --field=bootstrap');
                if (! $bootstrap['success'] || stripos((string) $bootstrap['output'], 'Successful') === false) {
                    return false;
                }
            }
            $result = $this->pods->runDrushCommand($env, $on ? self::MAINTENANCE_ON : self::MAINTENANCE_OFF);
            $action->appendLog(($on ? 'Maintenance mode on' : 'Maintenance mode off') . " on {$env->server?->name}" . ($result['success'] ? '.' : ' failed: ' . trim($this->text($result['output']))));

            return $result['success'];
        } catch (ServerExecutionUnavailableException $e) {
            $action->appendLog('Could not change maintenance mode: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * The Pod's router asks for a certificate once, when the container appears, and does not ask
     * again after a failed attempt until the container changes. A stop and start makes it ask again.
     */
    private function ensureCertificate(Site $site, Environment $env, Server $target, Action $action): void
    {
        $host = (string) parse_url((string) $env->url, PHP_URL_HOST);
        if ($host === '' || parse_url((string) $env->url, PHP_URL_SCHEME) !== 'https' || ! $target->public_ipv4) {
            return;
        }

        for ($attempt = 0; $attempt <= self::CERTIFICATE_RETRIES; $attempt++) {
            if ($attempt > 0) {
                $action->appendLog("{$target->name} has no valid certificate for {$host} yet; restarting {$env->name} so its router asks again ({$attempt} of " . self::CERTIFICATE_RETRIES . ')...');
                $this->pods->pauseEnvironment($env);
                $started = $this->pods->resumeEnvironment($site, $env);
                if (! $started['success']) {
                    throw new RuntimeException('Restarting it to get a certificate failed: ' . $this->text($started['output'] ?? ''));
                }
                Sleep::for(self::CERTIFICATE_WAIT_SECONDS)->seconds();
            }
            if ($this->certificateValid($host, $target->public_ipv4)) {
                return;
            }
        }

        throw new RuntimeException("{$target->name} could not get a valid certificate for {$host}.");
    }

    /** Only a certificate error counts as invalid, so a server this app cannot reach directly never fails a move. */
    private function certificateValid(string $host, string $ip): bool
    {
        try {
            // Pinned to the new server, because DNS here may still answer with the old one.
            Http::timeout(15)->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$ip}"]]])->get("https://{$host}/");
        } catch (ConnectionException $e) {
            return preg_match('/cURL error 60\b|certificate/i', $e->getMessage()) !== 1;
        }

        return true;
    }

    private function syncWorkers(Environment $env, Action $action): void
    {
        try {
            $this->pods->syncWorkers($env, true);
        } catch (ServerExecutionUnavailableException $e) {
            // Pods don't run workers yet, so the old copy had none running either.
            $action->appendLog($e->getMessage());
        }
    }

    /** @param  array<string, mixed>  $state */
    private function abandonBeforeSwitch(Environment $env, Server $source, Action $action, array $state, string $reason): void
    {
        $env->update(['server_id' => $source->id, 'status' => 'active', 'health_message' => "Move to another server failed: {$reason}"]);
        $env->setRelation('server', $source);
        if ($state['maintenance'] ?? false) {
            $this->setMaintenance($env, false, $action);
        }
        $action->fail("Move failed before anything changed: {$reason}");
    }

    /** @param  array<string, mixed>  $state */
    private function rollBack(Environment $env, Action $action, array $state, string $reason): void
    {
        $source = $this->serverFrom($state['source_server_id'] ?? null);
        $target = $this->serverFrom($state['target_server_id'] ?? null);
        if (! $source instanceof Server) {
            $action->fail("Move failed and the original server is gone: {$reason}");

            return;
        }
        $original = is_array($state['original'] ?? null) ? $state['original'] : [];
        $action->appendLog("Move failed: {$reason}. Putting {$env->name} back on {$source->name}...");

        $env->update([
            'server_id' => $source->id,
            'server_path' => $original['server_path'] ?? null,
            'url' => $original['url'] ?? $env->url,
            'drupal_docroot' => $original['drupal_docroot'] ?? null,
            'status' => 'active',
            'health_message' => "Move to {$target?->name} failed, so it still runs on {$source->name}: " . substr($reason, 0, 3000),
        ]);
        $env->setRelation('server', $source);
        $host = (string) parse_url((string) $env->url, PHP_URL_HOST);
        if ($host !== '') {
            $this->dns->point($host, $source);
        }
        if ($state['maintenance'] ?? false) {
            $this->setMaintenance($env, false, $action);
        }
        if ($target instanceof Server) {
            $warning = $this->removeCopy($env, $target, $host);
            if ($warning !== null) {
                $action->appendLog($warning);
            }
        }

        $action->fail("Move failed and {$env->name} is back on {$source->name}: {$reason}");
    }

    /** Removes the environment's copy from a server it no longer runs on. Returns a warning when something was left behind. */
    private function removeCopy(Environment $env, Server $server, string $host): ?string
    {
        try {
            $ok = $this->pods->removeEnvironmentFrom($env, $server);
            $site = $env->site;
            $othersStay = Environment::where('site_id', $env->site_id)->where('server_id', $server->id)->where('id', '!=', $env->id)->exists();
            if ($site instanceof Site && ! $othersStay) {
                $ok = $this->pods->removeSiteSidecarsFrom($site, $server) && $ok;
            }
        } catch (\Throwable $e) {
            Log::error('[POD] Could not remove moved environment copy', ['environment' => $env->id, 'server' => $server->slug, 'host' => $host, 'error' => $e->getMessage()]);
            $ok = false;
        }

        $slug = $env->site instanceof Site ? $env->site->slug : '';

        return $ok ? null : "Some of the copy on {$server->name} could not be removed; check the Pod for leftover lifna-{$slug} containers.";
    }

    /** @param  array<string, mixed>  $state */
    private function remember(Action $action, array $state): void
    {
        $action->update(['metadata' => array_merge($action->metadata ?? [], $state)]);
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function serverFrom(mixed $id): ?Server
    {
        return is_int($id) ? Server::find($id) : null;
    }
}
