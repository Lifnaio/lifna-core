<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Keeps git credentials out of tenant containers.
 *
 * Each git-backed environment gets a bare mirror in a Lifna-only volume. Only
 * short-lived broker containers that mount the mirror alone ever see the token.
 * The tenant checkout then syncs with the mirror through a second throwaway
 * container that has no credentials, so tenant-controlled git config and hooks
 * never run in a process that holds the token.
 */
class TenantGitMirror
{
    public const MIRROR_PATH = '/var/lib/lifna-git';

    private const CHECKOUT_PATH = '/var/www/html';

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function fetch(Environment $env, string $tenantVolume, string $image, bool $prune = false): array
    {
        return $this->locked($env, function () use ($env, $tenantVolume, $image, $prune): array {
            $remote = $this->remoteFetch($env, $image, $tenantVolume);
            if (! $remote['success']) {
                return $remote;
            }

            return $this->syncCheckoutFromMirror($env, $tenantVolume, $image, $prune);
        });
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function push(Environment $env, string $tenantVolume, string $image, string $source, string $destination, bool $setUpstream = false): array
    {
        return $this->locked($env, function () use ($env, $tenantVolume, $image, $source, $destination, $setUpstream): array {
            $this->ensureMirror($env, $image, $tenantVolume);

            $stage = 'refs/lifna-push/' . $destination;
            // Tenant checkout is mounted read-only and only the mirror's own git
            // process runs here, so tenant repo config can't execute anything.
            $collect = $this->run([
                ...$this->helperRun($image),
                '-v', $tenantVolume . ':' . self::CHECKOUT_PATH . ':ro',
                '-v', $this->volumeFor($tenantVolume) . ':' . self::MIRROR_PATH,
                '--entrypoint', 'git',
                $image,
                '-C', self::MIRROR_PATH,
                'fetch', '--no-tags', self::CHECKOUT_PATH,
                '+' . $this->qualifyRef($source) . ':' . $stage,
            ]);
            if (! $collect['success']) {
                return $collect;
            }

            $push = $this->brokerGit($env, $image, $tenantVolume, [
                'push', $this->remoteUrl($env->site), $stage . ':refs/heads/' . $destination,
            ]);
            if (! $push['success']) {
                return $push;
            }

            $this->run([
                ...$this->helperRun($image),
                '-v', $this->volumeFor($tenantVolume) . ':' . self::MIRROR_PATH,
                '--entrypoint', 'git',
                $image,
                '-C', self::MIRROR_PATH,
                'update-ref', 'refs/heads/' . $destination, $stage,
            ]);

            $sync = $this->syncCheckoutFromMirror($env, $tenantVolume, $image, prune: false);
            if ($sync['success'] && $setUpstream) {
                $this->tenantGit($env, $tenantVolume, $image, [
                    'branch', '--set-upstream-to=origin/' . $destination, $source,
                ]);
            }

            return [
                'success' => true,
                'output' => trim($push['output']),
                'exit_code' => 0,
            ];
        });
    }

    /**
     * Populates the mirror before a container's first boot so the entrypoint can
     * clone from it without credentials.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function prime(Environment $env, string $tenantVolume, string $image): array
    {
        return $this->locked($env, fn (): array => $this->remoteFetch($env, $image, $tenantVolume));
    }

    public function volumeFor(string $tenantVolume): string
    {
        return preg_replace('/-data$/', '', $tenantVolume) . '-git';
    }

    public static function remoteUrl(Site $site): string
    {
        $url = (string) $site->git_remote_url;

        // Older imports could embed credentials in the URL; never pass those on.
        return preg_replace('#^(https?://)[^/@]+@#i', '$1', $url);
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function remoteFetch(Environment $env, string $image, string $tenantVolume): array
    {
        $this->ensureMirror($env, $image, $tenantVolume);

        return $this->brokerGit($env, $image, $tenantVolume, [
            'fetch', '--prune', $this->remoteUrl($env->site),
            '+refs/heads/*:refs/heads/*',
            '+refs/tags/*:refs/tags/*',
        ]);
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function syncCheckoutFromMirror(Environment $env, string $tenantVolume, string $image, bool $prune): array
    {
        $args = ['fetch'];
        if ($prune) {
            $args[] = '--prune';
        }
        $args[] = self::MIRROR_PATH;
        $args[] = '+refs/heads/*:refs/remotes/origin/*';

        $result = $this->tenantGit($env, $tenantVolume, $image, $args);

        // A local fetch records the mirror path in FETCH_HEAD; drop it so
        // nothing in the checkout points at Lifna internals.
        $this->tenantShell($env, $tenantVolume, $image, 'rm -f ' . self::CHECKOUT_PATH . '/.git/FETCH_HEAD');

        return $result;
    }

    /**
     * Runs git in the tenant checkout with the mirror mounted read-only. No
     * credentials are present, so tenant hooks/config here can't leak anything.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function tenantGit(Environment $env, string $tenantVolume, string $image, array $args): array
    {
        return $this->run([
            ...$this->helperRun($image),
            '-v', $tenantVolume . ':' . self::CHECKOUT_PATH,
            '-v', $this->volumeFor($tenantVolume) . ':' . self::MIRROR_PATH . ':ro',
            '-w', self::CHECKOUT_PATH,
            '--entrypoint', 'git',
            $image,
            ...$args,
        ]);
    }

    private function tenantShell(Environment $env, string $tenantVolume, string $image, string $script): void
    {
        $this->run([
            ...$this->helperRun($image),
            '-v', $tenantVolume . ':' . self::CHECKOUT_PATH,
            '--entrypoint', 'sh',
            $image,
            '-c', $script,
        ]);
    }

    /**
     * The only place the credential is used: a container that mounts the
     * Lifna-owned mirror and nothing else. The token travels in the docker
     * client's environment (`-e NAME` without a value), never in argv.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function brokerGit(Environment $env, string $image, string $tenantVolume, array $args): array
    {
        $site = $env->site;
        $token = $this->tokenFor($site);
        $processEnv = ['GIT_TERMINAL_PROMPT' => '0'];
        $passEnv = ['-e', 'GIT_TERMINAL_PROMPT'];

        if ($token) {
            $processEnv += [
                'GIT_CONFIG_COUNT' => '1',
                'GIT_CONFIG_KEY_0' => 'http.' . $this->originOf($this->remoteUrl($site)) . '/.extraHeader',
                'GIT_CONFIG_VALUE_0' => 'Authorization: Basic ' . base64_encode('oauth2:' . $token),
            ];
            array_push($passEnv, '-e', 'GIT_CONFIG_COUNT', '-e', 'GIT_CONFIG_KEY_0', '-e', 'GIT_CONFIG_VALUE_0');
        }

        $result = $this->run([
            ...$this->helperRun($image),
            ...$passEnv,
            '-v', $this->volumeFor($tenantVolume) . ':' . self::MIRROR_PATH,
            '--entrypoint', 'git',
            $image,
            '-c', 'core.hooksPath=/dev/null',
            '-C', self::MIRROR_PATH,
            ...$args,
        ], $processEnv, timeout: 300);

        if ($token) {
            $result['output'] = str_replace($token, '[REDACTED]', $result['output']);
        }

        return $result;
    }

    private function ensureMirror(Environment $env, string $image, string $tenantVolume): void
    {
        $volume = $this->volumeFor($tenantVolume);
        $docker = config('lifna.docker.binary');

        if ($this->run([$docker, 'volume', 'inspect', $volume], timeout: 10)['success']) {
            return;
        }

        $this->run([$docker, 'volume', 'create', $volume], timeout: 10);
        $this->run([
            $docker, 'run', '--rm', '-u', 'root',
            '-v', $volume . ':' . self::MIRROR_PATH,
            '--entrypoint', 'sh',
            $image,
            '-c', 'test -f ' . self::MIRROR_PATH . '/HEAD || git init --bare -q ' . self::MIRROR_PATH
                . '; chown -R www-data:www-data ' . self::MIRROR_PATH,
        ]);
    }

    private function helperRun(string $image): array
    {
        return [
            config('lifna.docker.binary'), 'run', '--rm',
            '--network', config('lifna.docker.network'),
            '-u', 'www-data',
            '-e', 'HOME=/tmp',
        ];
    }

    private function tokenFor(?Site $site): ?string
    {
        if (! $site) {
            return null;
        }

        $token = $site->getGitTokenDecrypted();
        if (! $token && $site->type === 'github') {
            $token = $site->user?->getGithubTokenDecrypted();
        }

        return $token ?: null;
    }

    private function originOf(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private function qualifyRef(string $ref): string
    {
        return str_starts_with($ref, 'refs/') ? $ref : 'refs/heads/' . $ref;
    }

    private function locked(Environment $env, callable $callback): array
    {
        return Cache::lock('lifna:git-mirror:' . $env->id, 600)->block(300, $callback);
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function run(array $args, array $env = [], int $timeout = 120): array
    {
        $process = new Process($args, null, $env === [] ? null : $env);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => $e->getMessage(), 'exit_code' => 1];
        }

        return [
            'success' => $process->isSuccessful(),
            'output' => $process->getOutput() . $process->getErrorOutput(),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }
}
