<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ReleaseArtifactException;
use App\Models\BuildCommand;
use App\Models\Release;
use App\Models\Site;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Builds a release from one exact commit in a throwaway container, then hands the
 * result to ReleaseArtifactService. Repository code and its Composer/npm scripts are
 * treated as hostile: they run without the Git credential, the Docker socket,
 * lifna-net or any Lifna secret, and every trace is removed afterwards.
 */
class ReleaseBuilder
{
    private const string WORKDIR = '/build';

    private const int LOG_LIMIT = 200_000;

    private ?float $deadline = null;

    public function __construct(
        private readonly ReleaseArtifactService $artifacts,
        private readonly GitHubService $github,
        private readonly LogRedactor $redactor,
    ) {}

    /**
     * @param  string|null  $buildCommands  An environment's customised build commands; null runs the default Composer install.
     */
    public function build(Site $site, string $commit, ?string $ref = null, string $environmentType = 'production', ?Release $release = null, ?string $buildCommands = null): Release
    {
        $commit = strtolower(trim($commit));
        if (preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            throw new ReleaseArtifactException('A build needs the full 40-character commit SHA.');
        }
        if (blank($site->git_remote_url)) {
            throw new ReleaseArtifactException('This site has no Git repository to build from.');
        }

        $release ??= $site->releases()->create([
            'source_repository' => TenantGitMirror::remoteUrl($site),
            'source_commit' => $commit,
            'source_ref' => $ref,
            'status' => 'building',
        ]);
        $release->update(['build_started_at' => now(), 'heartbeat_at' => now()]);

        $token = $this->repositoryToken($site);
        $secrets = $token !== null ? [$token] : [];
        $image = $this->imageFor($site);
        $exportDir = $this->exportDirFor($release);
        $this->deadline = microtime(true) + config()->integer('lifna.releases.build.timeout_seconds', 1200);
        $validation = [];

        try {
            $this->step($release, 'Preparing build workspace', fn (): array => $this->prepareWorkspace($release, $image), $secrets);
            $this->step($release, "Checking out {$commit}", fn (): array => $this->fetchSource($release, $image, $site, $commit, $token), $secrets);
            if ($buildCommands === null) {
                $this->step($release, 'Installing dependencies', fn (): array => $this->runInContainer(
                    $release,
                    $image,
                    'set -e; if [ -f composer.json ]; then composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader; else echo "No composer.json; skipping."; fi',
                ), $secrets);
            } else {
                foreach (EnvironmentCommandService::lines($buildCommands) as $line) {
                    $this->step($release, '$ ' . $line, fn (): array => $this->runInContainer($release, $image, $line), $secrets);
                }
            }

            foreach ($this->buildCommands($site, $environmentType) as $command) {
                $this->step($release, "Compiling assets: {$command->name}", fn (): array => $this->runInContainer($release, $image, $command->command), $secrets);
            }

            $this->step($release, 'Running validation', fn (): array => $this->runInContainer(
                $release,
                $image,
                'set -e; if [ -f composer.json ]; then composer validate --no-check-publish --no-check-all --no-interaction; fi',
            ), $secrets);
            $validation['composer_validate'] = 'passed';

            $this->step($release, 'Exporting build output', fn (): array => $this->exportWorkspace($release, $image, $exportDir), $secrets);
            $this->assertNotCancelled($release);

            $release->appendBuildLog('==> Packaging release');
            $packaged = $this->artifacts->package($site, $exportDir, [
                'commit' => $commit,
                'ref' => $ref,
                'repository' => TenantGitMirror::remoteUrl($site),
                'builder' => 'lifna-core container (' . $image . ')',
                'validation' => $validation,
                'build_commands' => $buildCommands === null ? null : 'sha256:' . hash('sha256', $buildCommands),
            ], $secrets, $release);
            $packaged->appendBuildLog('==> Published release ' . $packaged->uid);
            $packaged->update([
                'build_finished_at' => now(),
                'provenance' => [...($packaged->provenance ?? []), 'environment_type' => $environmentType],
            ]);

            return $packaged;
        } catch (\Throwable $e) {
            $fresh = $release->fresh() ?? $release;
            $cancelled = $fresh->cancel_requested_at !== null;
            $reason = $cancelled ? 'Build cancelled.' : $this->redact($e->getMessage(), $secrets);
            $fresh->appendBuildLog('!! ' . $reason);
            $fresh->update([
                'status' => $cancelled ? 'cancelled' : 'failed',
                'failure_reason' => $reason,
                'build_finished_at' => now(),
            ]);

            throw new ReleaseArtifactException($reason, 0, $e);
        } finally {
            $this->cleanup($release->uid);
        }
    }

    /**
     * Turns a branch into the commit it points at right now, without a checkout and
     * without a tenant container, so artifact deploys never need Git on the target.
     */
    public function resolveCommit(Site $site, string $ref): string
    {
        $ref = trim($ref);
        if (preg_match('/^[0-9a-f]{40}$/i', $ref) === 1) {
            return strtolower($ref);
        }
        if (blank($site->git_remote_url)) {
            throw new ReleaseArtifactException('This site has no Git repository to build from.');
        }
        if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#', $ref) !== 1 || str_contains($ref, '..')) {
            throw new ReleaseArtifactException("\"{$ref}\" is not a valid branch name.");
        }

        $token = $this->repositoryToken($site);
        $url = TenantGitMirror::remoteUrl($site);
        [$env, $passEnv] = $this->gitCredentialEnv($url, $token);
        $result = $this->docker([
            'run', '--rm',
            '--network', config()->string('lifna.releases.build.network', 'bridge'),
            '--memory', '256m',
            '--pids-limit', '64',
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '-u', 'www-data',
            '-e', 'HOME=/tmp',
            ...$passEnv,
            '--entrypoint', 'git',
            $this->imageFor($site),
            'ls-remote', '--exit-code', $url, 'refs/heads/' . $ref,
        ], $env, 60);

        $commit = strtok(trim($result['output']), " \t\n");
        if (! $result['success'] || ! is_string($commit) || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            $detail = trim($this->redact($result['output'], $token !== null ? [$token] : []));

            throw new ReleaseArtifactException("Could not find branch {$ref} in the repository." . ($detail !== '' ? ' ' . mb_substr($detail, 0, 300) : ''));
        }

        return $commit;
    }

    /** Stops a running build. The worker notices on its next step or when its container dies. */
    public function cancel(Release $release): void
    {
        if ($release->status !== 'building') {
            return;
        }

        $release->update(['cancel_requested_at' => now()]);
        $this->docker(['rm', '-f', $this->nameFor($release->uid)], timeout: 30);
    }

    /**
     * Recover from crashed or killed workers: fail builds whose heartbeat stopped and
     * remove any build container, volume or export directory not owned by a live build.
     *
     * @return array{abandoned: int, removed: int}
     */
    public function reapAbandoned(?int $staleMinutes = null): array
    {
        $staleMinutes ??= config()->integer('lifna.releases.build.stale_minutes', 30);
        $cutoff = now()->subMinutes($staleMinutes);
        $abandoned = 0;
        $removed = 0;

        Release::query()
            ->where('status', 'building')
            ->where(fn ($query) => $query->where('heartbeat_at', '<', $cutoff)->orWhere(fn ($q) => $q->whereNull('heartbeat_at')->where('created_at', '<', $cutoff)))
            ->get()
            ->each(function (Release $release) use (&$abandoned): void {
                $release->appendBuildLog('!! Build abandoned: the worker stopped reporting.');
                $release->update([
                    'status' => 'failed',
                    'failure_reason' => 'Build abandoned: the worker stopped reporting. Start a new build.',
                    'build_finished_at' => now(),
                ]);
                $this->cleanup($release->uid);
                $abandoned++;
            });

        $live = Release::query()->where('status', 'building')->pluck('uid')->map(fn (mixed $uid): string => is_string($uid) ? $uid : '')->all();

        foreach ($this->leftoverBuildIds() as $uid) {
            if (! in_array($uid, $live, true)) {
                $this->cleanup($uid);
                $removed++;
            }
        }

        return ['abandoned' => $abandoned, 'removed' => $removed];
    }

    /**
     * @param  callable(): array{success: bool, output: string}  $run
     * @param  list<string>  $secrets
     */
    private function step(Release $release, string $label, callable $run, array $secrets): void
    {
        $this->assertNotCancelled($release);
        $release->appendBuildLog('==> ' . $label);

        $result = $run();
        $output = trim($this->redact($result['output'], $secrets));
        if ($output !== '') {
            $release->appendBuildLog(mb_substr($output, -20_000));
        }
        $this->trimLog($release);

        if (! $result['success']) {
            $this->assertNotCancelled($release);

            throw new ReleaseArtifactException("{$label} failed.");
        }
    }

    /** @return array{success: bool, output: string} */
    private function prepareWorkspace(Release $release, string $image): array
    {
        $volume = $this->nameFor($release->uid);
        $create = $this->docker(['volume', 'create', '--label', 'lifna.build=1', '--label', 'lifna.release=' . $release->uid, $volume], timeout: 30);
        if (! $create['success']) {
            return $create;
        }

        // Only ownership needs root; this container has no network and runs nothing from the repo.
        return $this->docker([
            'run', '--rm', '--network', 'none', '-u', 'root',
            '-v', $volume . ':' . self::WORKDIR,
            '--entrypoint', 'chown', $image, 'www-data:www-data', self::WORKDIR,
        ], timeout: 60);
    }

    /** @return array{success: bool, output: string} */
    private function fetchSource(Release $release, string $image, Site $site, string $commit, ?string $token): array
    {
        $url = TenantGitMirror::remoteUrl($site);
        [$env, $passEnv] = $this->gitCredentialEnv($url, $token);

        // .git is deleted in the same container, so no later step (or the artifact) sees history or remotes.
        $script = 'set -e; git init -q ' . self::WORKDIR . '; cd ' . self::WORKDIR . '; '
            . 'git -c core.hooksPath=/dev/null fetch -q --depth 1 --no-tags "$1" "$2"; '
            . 'git -c core.hooksPath=/dev/null -c advice.detachedHead=false checkout -q FETCH_HEAD; '
            . 'test "$(git rev-parse HEAD)" = "$2"; rm -rf .git; echo "Checked out $2"';

        return $this->runInContainer($release, $image, $script, [$url, $commit], $passEnv, $env);
    }

    /**
     * Handed over by name only, so the token is never in argv, `ps` or `docker inspect`.
     *
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function gitCredentialEnv(string $url, ?string $token): array
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0'];
        $passEnv = ['-e', 'GIT_TERMINAL_PROMPT'];
        if ($token !== null) {
            $env += [
                'GIT_CONFIG_COUNT' => '1',
                'GIT_CONFIG_KEY_0' => 'http.' . $this->originOf($url) . '/.extraHeader',
                'GIT_CONFIG_VALUE_0' => 'Authorization: Basic ' . base64_encode('x-access-token:' . $token),
            ];
            $passEnv = [...$passEnv, '-e', 'GIT_CONFIG_COUNT', '-e', 'GIT_CONFIG_KEY_0', '-e', 'GIT_CONFIG_VALUE_0'];
        }

        return [$env, $passEnv];
    }

    /** @return array{success: bool, output: string} */
    private function exportWorkspace(Release $release, string $image, string $exportDir): array
    {
        if (! is_dir($exportDir) && ! mkdir($exportDir, 0700, true) && ! is_dir($exportDir)) {
            return ['success' => false, 'output' => 'Could not create the export directory.'];
        }

        $tarball = $exportDir . '.tar';
        $handle = fopen($tarball, 'wb');
        if ($handle === false) {
            return ['success' => false, 'output' => 'Could not write the export archive.'];
        }

        $process = new Process([
            config()->string('lifna.docker.binary'), 'run', '--rm', '--network', 'none', '-u', 'www-data',
            '-v', $this->nameFor($release->uid) . ':' . self::WORKDIR,
            '--entrypoint', 'tar', $image, '-C', self::WORKDIR, '-cf', '-', '.',
        ]);
        $process->setTimeout($this->remainingSeconds());
        $errors = '';
        try {
            $process->run(function (string $type, string $buffer) use ($handle, &$errors): void {
                $type === Process::OUT ? fwrite($handle, $buffer) : $errors .= $buffer;
            });
        } catch (ProcessTimedOutException) {
            fclose($handle);

            return ['success' => false, 'output' => 'Build timed out while exporting.'];
        }
        fclose($handle);

        if (! $process->isSuccessful()) {
            return ['success' => false, 'output' => $errors];
        }

        $extract = new Process(['tar', '-xf', $tarball, '-C', $exportDir, '--no-same-owner', '--no-same-permissions']);
        $extract->setTimeout(600);
        $extract->run();
        @unlink($tarball);

        return ['success' => $extract->isSuccessful(), 'output' => $extract->getErrorOutput()];
    }

    /**
     * @param  list<string>  $arguments  Positional arguments for the script ($1, $2, …), kept out of the script text.
     * @param  list<string>  $passEnv
     * @param  array<string, string>  $processEnv
     * @return array{success: bool, output: string}
     */
    private function runInContainer(Release $release, string $image, string $script, array $arguments = [], array $passEnv = [], array $processEnv = []): array
    {
        return $this->docker([
            'run', '--rm',
            '--name', $this->nameFor($release->uid),
            '--label', 'lifna.build=1',
            '--label', 'lifna.release=' . $release->uid,
            '--network', config()->string('lifna.releases.build.network', 'bridge'),
            '--cpus', config()->string('lifna.releases.build.cpus', '2'),
            '--memory', config()->string('lifna.releases.build.memory', '2g'),
            '--pids-limit', (string) config()->integer('lifna.releases.build.pids', 1024),
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '-u', 'www-data',
            '-e', 'HOME=/tmp',
            '-e', 'COMPOSER_HOME=/tmp/composer',
            ...$passEnv,
            '-v', $this->nameFor($release->uid) . ':' . self::WORKDIR,
            '-w', self::WORKDIR,
            '--entrypoint', 'sh',
            $image,
            '-c', $script, 'sh', ...$arguments,
        ], $processEnv, $this->remainingSeconds(), $release);
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     * @return array{success: bool, output: string}
     */
    private function docker(array $args, array $env = [], ?float $timeout = 120, ?Release $heartbeat = null): array
    {
        $process = new Process([config()->string('lifna.docker.binary'), ...$args], null, $env === [] ? null : $env);
        $process->setTimeout($timeout);
        $lastBeat = microtime(true);

        try {
            $process->run(function () use ($heartbeat, &$lastBeat): void {
                if ($heartbeat instanceof Release && microtime(true) - $lastBeat > 30) {
                    $heartbeat->forceFill(['heartbeat_at' => now()])->saveQuietly();
                    $lastBeat = microtime(true);
                }
            });
        } catch (ProcessTimedOutException) {
            if ($heartbeat instanceof Release) {
                $this->docker(['rm', '-f', $this->nameFor($heartbeat->uid)], timeout: 30);
            }

            return ['success' => false, 'output' => 'Build timed out.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => $e->getMessage()];
        }

        return ['success' => $process->isSuccessful(), 'output' => $process->getOutput() . $process->getErrorOutput()];
    }

    private function cleanup(string $uid): void
    {
        $name = $this->nameFor($uid);
        $this->docker(['rm', '-f', $name], timeout: 30);
        $this->docker(['volume', 'rm', '-f', $name], timeout: 30);

        $dir = $this->exportDirFor($uid);
        @unlink($dir . '.tar');
        $this->removeDirectory($dir);
    }

    /** @return list<string> */
    private function leftoverBuildIds(): array
    {
        $ids = [];
        foreach ([
            ['ps', '-a', '--filter', 'label=lifna.build=1', '--format', '{{.Label "lifna.release"}}'],
            ['volume', 'ls', '--filter', 'label=lifna.build=1', '--format', '{{.Label "lifna.release"}}'],
        ] as $args) {
            $result = $this->docker($args, timeout: 30);
            if ($result['success']) {
                foreach (preg_split('/\s+/', trim($result['output'])) ?: [] as $uid) {
                    $ids[] = $uid;
                }
            }
        }

        $root = config()->string('lifna.releases.build.workspace_path');
        foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $entry) {
            if (preg_match('/^([0-9a-z]{26})(\.tar)?$/', $entry, $m) === 1) {
                $ids[] = $m[1];
            }
        }

        return array_values(array_unique(array_filter($ids, fn (string $uid): bool => preg_match('/^[0-9a-z]{26}$/', $uid) === 1)));
    }

    /** @return iterable<BuildCommand> */
    private function buildCommands(Site $site, string $environmentType): iterable
    {
        return BuildCommand::query()
            ->where('site_id', $site->id)
            ->where('enabled', true)
            ->orderBy('order')
            ->get()
            ->filter(fn (BuildCommand $command): bool => $command->appliesToEnvironment($environmentType));
    }

    private function repositoryToken(Site $site): ?string
    {
        if ($site->git_provider === 'github' || $site->type === 'github') {
            return $this->github->siteToken($site, readOnly: true);
        }

        return $site->getGitTokenDecrypted() ?: null;
    }

    private function imageFor(Site $site): string
    {
        $supported = config()->array('lifna.supported_php_versions', ['8.4']);
        $default = config()->string('lifna.default_php_version', '8.4');
        $version = in_array($site->php_version, $supported, true) ? (string) $site->php_version : $default;
        $image = config()->array('lifna.docker.runner_images', [])[$version] ?? null;

        return is_string($image) && $image !== '' ? $image : config()->string('lifna.docker.runner_image', 'lifna/drupal-runner:1.0');
    }

    private function assertNotCancelled(Release $release): void
    {
        if ($release->fresh()?->cancel_requested_at !== null) {
            throw new ReleaseArtifactException('Build cancelled.');
        }
        if ($this->remainingSeconds() <= 1) {
            throw new ReleaseArtifactException('Build timed out.');
        }
    }

    private function remainingSeconds(): float
    {
        return max(1.0, ($this->deadline ?? microtime(true) + 1200) - microtime(true));
    }

    private function trimLog(Release $release): void
    {
        $log = (string) $release->build_log;
        if (strlen($log) > self::LOG_LIMIT) {
            $release->update(['build_log' => '[earlier output trimmed]' . "\n" . substr($log, -self::LOG_LIMIT)]);
        }
    }

    /** @param  list<string>  $secrets */
    private function redact(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $text = str_replace([$secret, base64_encode('x-access-token:' . $secret)], '[REDACTED]', $text);
        }

        return $this->redactor->redact($text);
    }

    private function originOf(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private function nameFor(string $uid): string
    {
        return 'lifna-build-' . $uid;
    }

    private function exportDirFor(Release|string $release): string
    {
        $uid = $release instanceof Release ? $release->uid : $release;

        return rtrim(config()->string('lifna.releases.build.workspace_path'), '/') . '/' . $uid;
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            /** @var SplFileInfo $item */
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
