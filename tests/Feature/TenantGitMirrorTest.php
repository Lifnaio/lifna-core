<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\RealSiteProvisioningService;
use App\Services\TenantGitMirror;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * A stand-in `docker` that maps named volumes to local directories and runs
 * the container's entrypoint on the host, so the git flow runs for real.
 * Every call's argv and whether it saw a credential is logged as JSON lines.
 */
function fakeDockerRoot(): string
{
    $root = storage_path('framework/testing/git-mirror-' . Str::random(8));
    File::ensureDirectoryExists($root . '/volumes');

    $script = <<<'PHP'
#!/usr/bin/env php
<?php
$root = '__ROOT__';
$args = array_slice($argv, 1);
// Like real docker, a container only sees variables passed with -e. Containers
// run as www-data; on the host everything is one user, so git's ownership check
// is relaxed via the container HOME's .gitconfig.
@mkdir($root . '/home');
file_put_contents($root . '/home/.gitconfig', "[safe]\n\tdirectory = *\n[user]\n\tname = Test\n\temail = test@example.com\n");
$containerEnv = ['PATH' => getenv('PATH'), 'HOME' => $root . '/home'];
foreach ($args as $n => $arg) {
    if ($arg === '-e' && isset($args[$n + 1])) {
        [$name, $value] = array_pad(explode('=', $args[$n + 1], 2), 2, null);
        if ($name !== 'HOME') {
            $containerEnv[$name] = $value ?? (string) getenv($name);
        }
    }
}
file_put_contents($root . '/calls.jsonl', json_encode([
    'argv' => $args,
    'credential' => $containerEnv['GIT_CONFIG_VALUE_0'] ?? null,
]) . "\n", FILE_APPEND);

$cmd = $args[0] ?? '';
if ($cmd === 'volume') {
    $dir = $root . '/volumes/' . $args[2];
    if ($args[1] === 'inspect') exit(is_dir($dir) ? 0 : 1);
    if ($args[1] === 'create') { @mkdir($dir, 0777, true); exit(0); }
    exit(0);
}
if ($cmd === 'inspect') {
    echo file_exists($root . '/inspect.txt') ? file_get_contents($root . '/inspect.txt') : '';
    exit(0);
}
if ($cmd !== 'run') exit(0);

$mounts = []; $workdir = null; $entrypoint = null; $i = 1;
while ($i < count($args)) {
    $a = $args[$i];
    if ($a === '--rm') { $i++; continue; }
    if (in_array($a, ['--network', '-u', '-e'], true)) { $i += 2; continue; }
    if ($a === '-v') { [$vol, $path] = explode(':', $args[$i + 1]); $mounts[$path] = $root . '/volumes/' . $vol; @mkdir($mounts[$path], 0777, true); $i += 2; continue; }
    if ($a === '-w') { $workdir = $args[$i + 1]; $i += 2; continue; }
    if ($a === '--entrypoint') { $entrypoint = $args[$i + 1]; $i += 2; continue; }
    break;
}
$rest = array_slice($args, $i + 1);
uksort($mounts, fn ($a, $b) => strlen($b) - strlen($a));
$map = fn ($s) => str_replace(array_keys($mounts), array_values($mounts), $s);
$rest = array_map($map, $rest);
$cwd = $workdir ? $map($workdir) : null;
$line = escapeshellarg($entrypoint) . ' ' . implode(' ', array_map('escapeshellarg', $rest));
if ($cwd) $line = 'cd ' . escapeshellarg($cwd) . ' && ' . $line;
$proc = proc_open($line . ' 2>&1', [1 => STDOUT, 2 => STDERR], $pipes, null, $containerEnv);
exit(proc_close($proc));
PHP;

    file_put_contents($root . '/docker', str_replace('__ROOT__', $root, $script));
    chmod($root . '/docker', 0755);
    config(['lifna.docker.binary' => $root . '/docker']);

    return $root;
}

function hostGit(string $dir, string ...$args): string
{
    $process = new Process(['git', '-C', $dir, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', ...$args]);
    $process->mustRun();

    return trim($process->getOutput());
}

function dockerCalls(string $root): array
{
    return collect(file($root . '/calls.jsonl', FILE_IGNORE_NEW_LINES))
        ->map(fn ($line): mixed => json_decode($line, true))
        ->all();
}

function gitSiteWithCheckout(string $root, string $token): array
{
    $origin = $root . '/origin.git';
    hostGit($root, 'init', '-q', '--bare', '-b', 'main', $origin);

    $seed = $root . '/seed';
    hostGit($root, 'clone', '-q', $origin, $seed);
    file_put_contents($seed . '/composer.json', '{}');
    hostGit($seed, 'add', 'composer.json');
    hostGit($seed, 'commit', '-q', '-m', 'Initial');
    hostGit($seed, 'push', '-q', 'origin', 'HEAD:main');

    $user = User::factory()->create();
    $user->github_token = $token;
    $user->save();

    $site = Site::factory()->for($user)->create([
        'slug' => 'mirror',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'file://' . $origin,
        'git_default_branch' => 'main',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'lifna-mirror-main-' . $site->id . '-data',
    ]);

    // An existing checkout from before this change, with the token in its remote.
    $checkout = $root . '/volumes/' . $env->server_path;
    hostGit($root, 'clone', '-q', $origin, $checkout);
    hostGit($checkout, 'remote', 'set-url', 'origin', "https://oauth2:{$token}@github.com/acme/site.git");

    return [$site, $env, $origin, $seed, $checkout];
}

test('git fetch reaches the remote through the mirror without the token entering the tenant checkout', function (): void {
    $root = fakeDockerRoot();
    [, $env, , $seed, $checkout] = gitSiteWithCheckout($root, 'gho_secret_token');

    file_put_contents($seed . '/README.md', 'new');
    hostGit($seed, 'add', 'README.md');
    hostGit($seed, 'commit', '-q', '-m', 'Upstream change');
    hostGit($seed, 'push', '-q', 'origin', 'HEAD:main');
    $upstream = hostGit($seed, 'rev-parse', 'HEAD');

    $result = (new RealSiteProvisioningService)->runGitCommand($env, ['fetch', 'origin']);

    expect($result['success'])->toBeTrue($result['output'])
        ->and(hostGit($checkout, 'rev-parse', 'origin/main'))->toBe($upstream)
        ->and(file_exists($checkout . '/.git/FETCH_HEAD'))->toBeFalse();

    foreach (dockerCalls($root) as $call) {
        expect(implode(' ', $call['argv']))->not->toContain('gho_secret_token');
        if ($call['credential'] !== null) {
            // Credentialed calls mount the mirror volume and nothing else.
            expect(implode(' ', $call['argv']))->not->toContain($env->server_path . ':');
        }
    }
    expect(collect(dockerCalls($root))->pluck('credential')->filter()->first())
        ->toBe('Authorization: Basic ' . base64_encode('oauth2:gho_secret_token'));

    File::deleteDirectory($root);
});

test('git push sends the tenant branch to the remote through the mirror', function (): void {
    $root = fakeDockerRoot();
    [, $env, $origin, , $checkout] = gitSiteWithCheckout($root, 'gho_secret_token');

    hostGit($checkout, 'checkout', '-q', '-b', 'pilot/update');
    file_put_contents($checkout . '/composer.lock', '{}');
    hostGit($checkout, 'add', 'composer.lock');
    hostGit($checkout, 'commit', '-q', '-m', 'Pilot update');
    $sha = hostGit($checkout, 'rev-parse', 'HEAD');

    $result = (new RealSiteProvisioningService)->runGitCommand($env, ['push', '--set-upstream', 'origin', 'pilot/update']);

    expect($result['success'])->toBeTrue($result['output'])
        ->and(hostGit($origin, 'rev-parse', 'refs/heads/pilot/update'))->toBe($sha)
        ->and(hostGit($checkout, 'rev-parse', 'origin/pilot/update'))->toBe($sha)
        ->and(hostGit($checkout, 'rev-parse', '--abbrev-ref', 'pilot/update@{upstream}'))->toBe('origin/pilot/update');

    foreach (dockerCalls($root) as $call) {
        expect(implode(' ', $call['argv']))->not->toContain('gho_secret_token');
        if ($call['credential'] !== null) {
            expect(implode(' ', $call['argv']))->not->toContain($env->server_path . ':');
        }
    }

    File::deleteDirectory($root);
});

test('git push reports failure when the remote rejects it', function (): void {
    $root = fakeDockerRoot();
    [, $env, , $seed, $checkout] = gitSiteWithCheckout($root, 'gho_secret_token');

    file_put_contents($seed . '/README.md', 'diverged');
    hostGit($seed, 'add', 'README.md');
    hostGit($seed, 'commit', '-q', '-m', 'Upstream change');
    hostGit($seed, 'push', '-q', 'origin', 'HEAD:main');

    file_put_contents($checkout . '/local.txt', 'local');
    hostGit($checkout, 'add', 'local.txt');
    hostGit($checkout, 'commit', '-q', '-m', 'Local change');

    $result = (new RealSiteProvisioningService)->runGitCommand($env, ['push', 'origin', 'main']);

    expect($result['success'])->toBeFalse();

    File::deleteDirectory($root);
});

test('new git environments mount the mirror read-only and never receive the token', function (): void {
    $root = fakeDockerRoot();
    [$site, $env] = gitSiteWithCheckout($root, 'gho_secret_token');
    $site->update(['git_token' => 'gho_secret_token']);

    // The fake docker "starts" the container by running the image name as a
    // command, which fails, so provisioning stops right after `docker run -d`.
    (new RealSiteProvisioningService)->createEnvironment($site->fresh(), $env->fresh());

    $run = collect(dockerCalls($root))->first(fn ($call): bool => ($call['argv'][1] ?? null) === '-d');
    $argv = implode(' ', $run['argv']);

    expect($run['credential'])->toBeNull()
        ->and($argv)->not->toContain('gho_secret_token')
        ->and($argv)->not->toContain('LIFNA_GIT_TOKEN')
        ->and($argv)->toContain('lifna-mirror-main-' . $site->id . '-git:/var/lib/lifna-git:ro')
        ->and($argv)->toContain('LIFNA_GIT_MIRROR=/var/lib/lifna-git');

    File::deleteDirectory($root);
});

test('a new git environment fails before starting a container when the repository cannot be fetched', function (): void {
    $root = fakeDockerRoot();
    [$site] = gitSiteWithCheckout($root, 'gho_secret_token');
    $site->update(['git_remote_url' => 'file://' . $root . '/missing.git', 'git_token' => 'gho_secret_token']);
    $env = Environment::factory()->for($site)->create(['slug' => 'dev', 'server_path' => null]);

    $result = (new RealSiteProvisioningService)->createEnvironment($site->fresh(), $env);

    expect($result)->toBeFalse()
        ->and($env->fresh()->status)->toBe('failed')
        ->and($env->fresh()->health_message)->toStartWith('Could not fetch the git repository')
        ->and(collect(dockerCalls($root))->contains(fn ($call): bool => ($call['argv'][1] ?? null) === '-d'))->toBeFalse();

    File::deleteDirectory($root);
});

test('scrubbing strips the token from the checkout remote and flags containers that still carry it', function (): void {
    $root = fakeDockerRoot();
    [, $env] = gitSiteWithCheckout($root, 'gho_secret_token');
    file_put_contents($root . '/inspect.txt', "PATH=/usr/bin\nLIFNA_GIT_TOKEN=gho_secret_token\n");

    $result = (new RealSiteProvisioningService)->scrubGitCredentials($env);

    $exec = collect(dockerCalls($root))->first(fn ($call): bool => $call['argv'][0] === 'exec');

    expect($result['token_in_container_env'])->toBeTrue()
        ->and($result['recreated'])->toBeFalse()
        ->and(end($exec['argv']))->toContain("git remote set-url origin 'file://")
        ->and(end($exec['argv']))->toContain('rm -f .git/FETCH_HEAD');

    File::deleteDirectory($root);
});

test('scrubbing reports a clean container', function (): void {
    $root = fakeDockerRoot();
    [, $env] = gitSiteWithCheckout($root, 'gho_secret_token');
    file_put_contents($root . '/inspect.txt', "PATH=/usr/bin\nLIFNA_GIT_URL=https://github.com/acme/site.git\n");

    $result = (new RealSiteProvisioningService)->scrubGitCredentials($env);

    expect($result['success'])->toBeTrue()
        ->and($result['token_in_container_env'])->toBeFalse();

    File::deleteDirectory($root);
});

test('remote urls never carry embedded credentials', function (): void {
    $site = Site::factory()->make(['git_remote_url' => 'https://oauth2:gho_old@github.com/acme/site.git']);

    expect(TenantGitMirror::remoteUrl($site))->toBe('https://github.com/acme/site.git');
});

test('scrub command lists git environments and succeeds when nothing is exposed', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    Environment::factory()->for($site)->create(['slug' => 'main', 'server_path' => 'lifna-x-main-data']);

    $this->artisan('lifna:scrub-git-credentials')
        ->expectsOutputToContain("{$site->slug}/main: clean.")
        ->assertSuccessful();
});

/**
 * A site created from a starter whose checkout has never been a git repository,
 * now pointed at an origin that is either empty or already has code.
 */
function starterSiteWithCheckout(string $root, bool $originHasCode): array
{
    $origin = $root . '/origin.git';
    hostGit($root, 'init', '-q', '--bare', '-b', 'main', $origin);
    $upstream = null;
    if ($originHasCode) {
        $seed = $root . '/seed';
        hostGit($root, 'clone', '-q', $origin, $seed);
        file_put_contents($seed . '/composer.json', '{"name": "acme/upstream"}');
        hostGit($seed, 'add', 'composer.json');
        hostGit($seed, 'commit', '-q', '-m', 'Upstream');
        hostGit($seed, 'push', '-q', 'origin', 'HEAD:main');
        $upstream = hostGit($seed, 'rev-parse', 'HEAD');
    }

    $user = User::factory()->create();
    $user->github_token = 'gho_secret_token';
    $user->save();

    $site = Site::factory()->for($user)->create([
        'slug' => 'starter',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'file://' . $origin,
        'git_default_branch' => 'main',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'branch' => 'main',
        'server_path' => 'lifna-starter-main-' . $site->id . '-data',
    ]);

    $checkout = $root . '/volumes/' . $env->server_path;
    foreach ([
        'composer.json' => '{"name": "acme/starter"}',
        'web/modules/custom/acme/acme.module' => '<?php',
        'vendor/autoload.php' => '<?php',
        'web/core/index.php' => '<?php',
        'web/sites/default/settings.php' => '<?php $settings["hash_salt"] = "secret";',
        'web/sites/default/lifna.settings.php' => '<?php',
        'web/sites/default/files/logo.png' => 'png',
        'db/drupal.sqlite' => 'sqlite',
    ] as $path => $contents) {
        File::ensureDirectoryExists(dirname($checkout . '/' . $path));
        file_put_contents($checkout . '/' . $path, $contents);
    }

    return [$site, $env, $origin, $checkout, $upstream];
}

test('connecting an empty repository commits the starter code and pushes it without dependencies, uploads or secrets', function (): void {
    $root = fakeDockerRoot();
    [, $env, $origin] = starterSiteWithCheckout($root, originHasCode: false);
    $provisioner = new RealSiteProvisioningService;

    $connected = $provisioner->connectRepository($env);
    $pushed = $provisioner->runGitCommand($env, ['push', '--set-upstream', 'origin', 'main']);

    expect($connected['success'])->toBeTrue($connected['output'])
        ->and($connected['branches'])->toBe([])
        ->and($pushed['success'])->toBeTrue($pushed['output'])
        ->and(explode("\n", hostGit($origin, 'ls-tree', '-r', '--name-only', 'main')))
        ->toBe(['.gitignore', 'composer.json', 'web/modules/custom/acme/acme.module']);

    foreach (dockerCalls($root) as $call) {
        expect(implode(' ', $call['argv']))->not->toContain('gho_secret_token');
        if ($call['credential'] !== null) {
            expect(implode(' ', $call['argv']))->not->toContain($env->server_path . ':');
        }
    }

    File::deleteDirectory($root);
});

test('connecting a repository that has code fetches it and keeps the site code on a local branch', function (): void {
    $root = fakeDockerRoot();
    [, $env, , $checkout, $upstream] = starterSiteWithCheckout($root, originHasCode: true);

    $connected = (new RealSiteProvisioningService)->connectRepository($env);

    expect($connected['success'])->toBeTrue($connected['output'])
        ->and($connected['branches'])->toBe(['main'])
        ->and(hostGit($checkout, 'rev-parse', 'origin/main'))->toBe($upstream)
        ->and(hostGit($checkout, 'log', '-1', '--format=%s', 'lifna/before-repository'))->toBe('Site code before connecting this repository')
        ->and(hostGit($checkout, 'remote', 'get-url', 'origin'))->toStartWith('file://')
        ->and(file_exists($checkout . '/.git/FETCH_HEAD'))->toBeFalse();

    File::deleteDirectory($root);
});

test('a key in the starter code stops the connection, and rolling back leaves the checkout as it was', function (): void {
    $root = fakeDockerRoot();
    [, $env, $origin, $checkout] = starterSiteWithCheckout($root, originHasCode: false);
    file_put_contents($checkout . '/web/modules/custom/acme/deploy.pem', "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----\n");
    file_put_contents($checkout . '/web/modules/custom/acme/acme.install', "<?php // \$key = 'ghp_" . str_repeat('a', 36) . "';");
    $provisioner = new RealSiteProvisioningService;

    $connected = $provisioner->connectRepository($env);

    expect($connected['success'])->toBeFalse()
        ->and(TenantGitMirror::sensitivePaths($connected['output']))->toContain('web/modules/custom/acme/acme.install')
        ->and(hostGit($origin, 'for-each-ref'))->toBe('');

    $undo = $provisioner->finishRepositoryConnection($env, rollBack: true);

    expect($undo['success'])->toBeTrue($undo['output'])
        ->and(is_dir($checkout . '/.git'))->toBeFalse()
        ->and(file_exists($checkout . '/.gitignore'))->toBeFalse()
        ->and(is_dir($checkout . '/.lifna-connect'))->toBeFalse()
        ->and(file_get_contents($checkout . '/composer.json'))->toBe('{"name": "acme/starter"}');

    File::deleteDirectory($root);
});

test('rolling back restores a checkout that already had its own git history', function (): void {
    $root = fakeDockerRoot();
    [, $env, , $checkout] = starterSiteWithCheckout($root, originHasCode: true);
    hostGit($checkout, 'init', '-q', '-b', 'main');
    file_put_contents($checkout . '/.gitignore', "/vendor/\n");
    hostGit($checkout, 'add', 'composer.json', '.gitignore');
    hostGit($checkout, '-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'Own history');
    $before = hostGit($checkout, 'rev-parse', 'HEAD');
    $provisioner = new RealSiteProvisioningService;

    expect($provisioner->connectRepository($env)['success'])->toBeTrue();
    expect(hostGit($checkout, 'remote'))->toBe('origin');

    $provisioner->finishRepositoryConnection($env, rollBack: true);

    expect(hostGit($checkout, 'rev-parse', 'HEAD'))->toBe($before)
        ->and(hostGit($checkout, 'remote'))->toBe('')
        ->and(hostGit($checkout, 'branch', '--list', 'lifna/before-repository'))->toBe('')
        ->and(file_get_contents($checkout . '/.gitignore'))->toBe("/vendor/\n");

    File::deleteDirectory($root);
});

test('keeping the connection removes the saved state from the checkout', function (): void {
    $root = fakeDockerRoot();
    [, $env, , $checkout] = starterSiteWithCheckout($root, originHasCode: false);
    $provisioner = new RealSiteProvisioningService;

    $provisioner->connectRepository($env);
    expect(is_dir($checkout . '/.lifna-connect'))->toBeTrue();

    $provisioner->finishRepositoryConnection($env, rollBack: false);

    expect(is_dir($checkout . '/.lifna-connect'))->toBeFalse()
        ->and(is_dir($checkout . '/.git'))->toBeTrue();

    File::deleteDirectory($root);
});
