<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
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

    private const string CHECKOUT_PATH = '/var/www/html';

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
            $this->ensureMirror($image, $tenantVolume);

            $stage = 'refs/lifna-push/' . $destination;
            // Tenant checkout is mounted read-only and only the mirror's own git
            // process runs here, so tenant repo config can't execute anything.
            $collect = $this->run([
                ...$this->helperRun(),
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
                'push', static::remoteUrl($this->siteOf($env)), $stage . ':refs/heads/' . $destination,
            ]);
            if (! $push['success']) {
                return $push;
            }

            $this->run([
                ...$this->helperRun(),
                '-v', $this->volumeFor($tenantVolume) . ':' . self::MIRROR_PATH,
                '--entrypoint', 'git',
                $image,
                '-C', self::MIRROR_PATH,
                'update-ref', 'refs/heads/' . $destination, $stage,
            ]);

            $sync = $this->syncCheckoutFromMirror($env, $tenantVolume, $image, prune: false);
            if ($sync['success'] && $setUpstream) {
                $this->tenantGit($tenantVolume, $image, [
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
     * Turns a checkout that was never git-backed into a repository tracking the
     * site's remote. The current code is committed first, on the environment's
     * branch and on lifna/before-repository, so a later reset to the remote can't
     * lose it.
     *
     * @return array{success: bool, output: string, exit_code: int, branches: list<string>}
     */
    public function attach(Environment $env, string $tenantVolume, string $image, string $branch): array
    {
        return $this->locked($env, function () use ($env, $tenantVolume, $image, $branch): array {
            $remote = $this->remoteFetch($env, $image, $tenantVolume);
            if (! $remote['success']) {
                return $this->withoutBranches($remote);
            }

            $init = $this->run([
                ...$this->helperRun(),
                '-e', 'LIFNA_BRANCH=' . $branch,
                '-e', 'LIFNA_ORIGIN=' . static::remoteUrl($this->siteOf($env)),
                '-v', $tenantVolume . ':' . self::CHECKOUT_PATH,
                '-w', self::CHECKOUT_PATH,
                '--entrypoint', 'sh',
                $image,
                '-c', $this->attachScript(),
            ]);
            if (! $init['success']) {
                return $this->withoutBranches($init);
            }

            $sync = $this->syncCheckoutFromMirror($env, $tenantVolume, $image, prune: true);
            if (! $sync['success']) {
                return $this->withoutBranches($sync);
            }

            $heads = $this->run([
                ...$this->helperRun(),
                '-v', $this->volumeFor($tenantVolume) . ':' . self::MIRROR_PATH . ':ro',
                '--entrypoint', 'git',
                $image,
                '-C', self::MIRROR_PATH,
                'for-each-ref', '--format=%(refname:short)', 'refs/heads/',
            ]);

            return [
                'success' => $heads['success'],
                'output' => trim($init['output'] . "\n" . $heads['output']),
                'exit_code' => $heads['exit_code'],
                'branches' => $heads['success']
                    ? array_values(array_filter(array_map(trim(...), explode("\n", $heads['output']))))
                    : [],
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
        return preg_replace('#^(https?://)[^/@]+@#i', '$1', $url) ?? $url;
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function remoteFetch(Environment $env, string $image, string $tenantVolume): array
    {
        $this->ensureMirror($image, $tenantVolume);

        return $this->brokerGit($env, $image, $tenantVolume, [
            'fetch', '--prune', static::remoteUrl($this->siteOf($env)),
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

        $result = $this->tenantGit($tenantVolume, $image, $args);

        // A local fetch records the mirror path in FETCH_HEAD; drop it so
        // nothing in the checkout points at Lifna internals.
        $this->tenantShell($tenantVolume, $image, 'rm -f ' . self::CHECKOUT_PATH . '/.git/FETCH_HEAD');

        return $result;
    }

    /**
     * Runs git in the tenant checkout with the mirror mounted read-only. No
     * credentials are present, so tenant hooks/config here can't leak anything.
     *
     * @param  list<string>  $args
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function tenantGit(string $tenantVolume, string $image, array $args): array
    {
        return $this->run([
            ...$this->helperRun(),
            '-v', $tenantVolume . ':' . self::CHECKOUT_PATH,
            '-v', $this->volumeFor($tenantVolume) . ':' . self::MIRROR_PATH . ':ro',
            '-w', self::CHECKOUT_PATH,
            '--entrypoint', 'git',
            $image,
            ...$args,
        ]);
    }

    private function tenantShell(string $tenantVolume, string $image, string $script): void
    {
        $this->run([
            ...$this->helperRun(),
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
     * @param  list<string>  $args
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function brokerGit(Environment $env, string $image, string $tenantVolume, array $args): array
    {
        $site = $this->siteOf($env);
        $token = $this->tokenFor($site);
        $processEnv = ['GIT_TERMINAL_PROMPT' => '0'];
        $passEnv = ['-e', 'GIT_TERMINAL_PROMPT'];

        if ($token) {
            $processEnv += [
                'GIT_CONFIG_COUNT' => '1',
                'GIT_CONFIG_KEY_0' => 'http.' . $this->originOf(static::remoteUrl($site)) . '/.extraHeader',
                'GIT_CONFIG_VALUE_0' => 'Authorization: Basic ' . base64_encode('oauth2:' . $token),
            ];
            $passEnv[] = '-e';
            $passEnv[] = 'GIT_CONFIG_COUNT';
            $passEnv[] = '-e';
            $passEnv[] = 'GIT_CONFIG_KEY_0';
            $passEnv[] = '-e';
            $passEnv[] = 'GIT_CONFIG_VALUE_0';
        }

        $result = $this->run([
            ...$this->helperRun(),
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

    private function ensureMirror(string $image, string $tenantVolume): void
    {
        $volume = $this->volumeFor($tenantVolume);
        $docker = LocalDocker::binary();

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

    /**
     * @param  array{success: bool, output: string, exit_code: int}  $result
     * @return array{success: bool, output: string, exit_code: int, branches: list<string>}
     */
    private function withoutBranches(array $result): array
    {
        return [...$result, 'branches' => []];
    }

    private function attachScript(): string
    {
        // Dependencies, uploads, the SQLite database and settings files holding
        // the hash salt or credentials must never reach the customer's repository.
        $ignored = [
            '/vendor/', '/web/core/', '/web/modules/contrib/', '/web/themes/contrib/', '/web/profiles/contrib/',
            '/web/libraries/', '**/sites/*/files/', '**/sites/*/settings.php', '**/sites/*/settings.local.php',
            '**/sites/*/lifna.settings.php', '/db/', '/private/', '/.lifna-install-pending',
        ];
        $patterns = implode(' ', array_map(escapeshellarg(...), $ignored));

        return <<<SH
set -e
if [ ! -d .git ]; then
    git init -q
    git symbolic-ref HEAD "refs/heads/\$LIFNA_BRANCH"
fi
git remote remove origin >/dev/null 2>&1 || true
git remote add origin "\$LIFNA_ORIGIN"
touch .gitignore
for pattern in {$patterns}; do
    grep -qxF "\$pattern" .gitignore || printf '%s\\n' "\$pattern" >> .gitignore
done
git add -A
if ! git diff --cached --quiet; then
    git -c user.name=Lifna -c user.email=noreply@lifna.io commit -q -m "Site code before connecting this repository"
fi
if git rev-parse --verify -q HEAD >/dev/null; then
    git branch -f lifna/before-repository HEAD
fi
SH;
    }

    /**
     * @return list<string>
     */
    private function helperRun(): array
    {
        return [
            LocalDocker::binary(), 'run', '--rm',
            '--network', config()->string('lifna.docker.network'),
            '-u', 'www-data',
            '-e', 'HOME=/tmp',
        ];
    }

    private function tokenFor(Site $site): ?string
    {
        if ($site->git_provider === 'github' || $site->type === 'github') {
            return app(GitHubService::class)->siteToken($site);
        }

        return $site->getGitTokenDecrypted() ?: null;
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

    /**
     * @param  callable(): array{success: bool, output: string, exit_code: int}  $callback
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function locked(Environment $env, callable $callback): array
    {
        $lock = Cache::lock('lifna:git-mirror:' . $env->id, 600);
        $lock->block(300);

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function siteOf(Environment $env): Site
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            throw new RuntimeException("Environment {$env->id} has no site.");
        }

        return $site;
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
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
