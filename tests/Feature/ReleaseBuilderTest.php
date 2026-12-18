<?php

use App\Exceptions\ReleaseArtifactException;
use App\Jobs\BuildReleaseJob;
use App\Models\Release;
use App\Models\Site;
use App\Services\ReleaseBuilder;
use App\Services\ReleaseSigner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

const BUILD_TEST_TOKEN = 'glpat-build-credential-0123456789';

/**
 * A stand-in `docker` that maps named volumes to directories and runs the
 * container's command on the host with only the variables passed by -e, so the
 * real git and tar flow runs. Each call is logged with whether it saw the credential.
 */
function fakeBuildDocker(string $root): void
{
    File::ensureDirectoryExists($root . '/volumes');
    File::ensureDirectoryExists($root . '/bin');
    File::ensureDirectoryExists($root . '/home');
    file_put_contents($root . '/home/.gitconfig', "[safe]\n\tdirectory = *\n[user]\n\tname = Test\n\temail = test@example.com\n");

    // Composer stand-in: installs a vendor tree, or fails when told to.
    file_put_contents($root . '/bin/composer', <<<SH
#!/bin/sh
if [ "\$1" = "install" ]; then
  if [ -f "{$root}/fail-composer" ]; then echo "Your requirements could not be resolved"; exit 1; fi
  mkdir -p vendor/composer && echo '<?php // autoload' > vendor/autoload.php && echo "Installing dependencies from lock file"
fi
exit 0
SH);
    chmod($root . '/bin/composer', 0755);

    $script = <<<'PHP'
#!/usr/bin/env php
<?php
$root = '__ROOT__';
$args = array_slice($argv, 1);
$env = ['PATH' => $root . '/bin:' . getenv('PATH'), 'HOME' => $root . '/home'];
foreach ($args as $n => $arg) {
    if ($arg === '-e' && isset($args[$n + 1])) {
        [$name, $value] = array_pad(explode('=', $args[$n + 1], 2), 2, null);
        if ($name !== 'HOME') {
            $env[$name] = $value ?? (string) getenv($name);
        }
    }
}
file_put_contents($root . '/calls.jsonl', json_encode(['argv' => $args, 'credential' => $env['GIT_CONFIG_VALUE_0'] ?? null]) . "\n", FILE_APPEND);

$cmd = $args[0] ?? '';
if ($cmd === 'volume') {
    if ($args[1] === 'create') {
        $name = end($args);
        @mkdir($root . '/volumes/' . $name, 0777, true);
        exit(0);
    }
    if ($args[1] === 'rm') { exec('rm -rf ' . escapeshellarg($root . '/volumes/' . end($args))); exit(0); }
    if ($args[1] === 'ls') {
        foreach (glob($root . '/volumes/lifna-build-*') ?: [] as $dir) echo substr(basename($dir), strlen('lifna-build-')) . "\n";
        exit(0);
    }
    exit(0);
}
if ($cmd === 'ps') { echo @file_get_contents($root . '/containers.txt'); exit(0); }
if ($cmd === 'rm') { exit(0); }
if ($cmd !== 'run') exit(0);

$valued = ['--name', '--label', '--network', '--cpus', '--memory', '--pids-limit', '--cap-drop', '--security-opt', '-u', '-e'];
$mounts = []; $workdir = null; $entrypoint = null; $i = 1;
while ($i < count($args)) {
    $a = $args[$i];
    if ($a === '--rm') { $i++; continue; }
    if (in_array($a, $valued, true)) { $i += 2; continue; }
    if ($a === '-v') { [$vol, $path] = explode(':', $args[$i + 1]); $mounts[$path] = $root . '/volumes/' . $vol; @mkdir($mounts[$path], 0777, true); $i += 2; continue; }
    if ($a === '-w') { $workdir = $args[$i + 1]; $i += 2; continue; }
    if ($a === '--entrypoint') { $entrypoint = $args[$i + 1]; $i += 2; continue; }
    break;
}
if ($entrypoint === 'chown') exit(0);
$rest = array_slice($args, $i + 1);
$map = fn ($s) => str_replace(array_keys($mounts), array_values($mounts), $s);
$rest = array_map($map, $rest);
$line = escapeshellarg($entrypoint) . ' ' . implode(' ', array_map('escapeshellarg', $rest));
if ($workdir) $line = 'cd ' . escapeshellarg($map($workdir)) . ' && ' . $line;
$proc = proc_open($line, [1 => STDOUT, 2 => STDERR], $pipes, null, $env);
exit(proc_close($proc));
PHP;

    file_put_contents($root . '/docker', str_replace('__ROOT__', $root, $script));
    chmod($root . '/docker', 0755);
}

/** @return array{url: string, first: string, second: string} */
function buildTestRepository(string $root): array
{
    $repo = $root . '/origin';
    File::ensureDirectoryExists($repo . '/web/modules/custom/shop');
    $git = function (array $args) use ($repo): string {
        $process = new Process(['git', ...$args], $repo, ['HOME' => dirname($repo) . '/home']);
        $process->mustRun();

        return trim($process->getOutput());
    };

    $git(['init', '-q', '-b', 'main']);
    $git(['config', 'uploadpack.allowAnySHA1InWant', 'true']);
    file_put_contents($repo . '/composer.json', json_encode(['require' => ['php' => '^8.3']]));
    file_put_contents($repo . '/composer.lock', json_encode(['packages' => [['name' => 'drupal/core', 'version' => '11.1.0']], 'packages-dev' => []]));
    file_put_contents($repo . '/web/index.php', '<?php // first');
    $git(['add', '-A']);
    $git(['commit', '-q', '-m', 'First']);
    $first = $git(['rev-parse', 'HEAD']);

    file_put_contents($repo . '/web/index.php', '<?php // second');
    $git(['commit', '-q', '-am', 'Second']);

    return ['url' => 'file://' . $repo, 'first' => $first, 'second' => $git(['rev-parse', 'HEAD'])];
}

/** @return list<array{argv: list<string>, credential: string|null}> */
function buildDockerCalls(string $root): array
{
    if (! is_file($root . '/calls.jsonl')) {
        return [];
    }

    return array_map(fn (string $line): array => json_decode($line, true), array_filter(explode("\n", (string) file_get_contents($root . '/calls.jsonl'))));
}

function buildTestArchive(Release $release): string
{
    $listing = new Process(['tar', '-tzf', Storage::disk('releases')->path((string) $release->artifact_path)]);
    $listing->mustRun();

    return $listing->getOutput();
}

beforeEach(function (): void {
    Storage::fake('releases');
    config()->set('lifna.releases.disk', 'releases');
    config()->set('lifna.releases.signing_key', ReleaseSigner::generateKeyPair()['secret']);

    $this->root = storage_path('framework/testing/release-build-' . Str::random(8));
    fakeBuildDocker($this->root);
    $this->repo = buildTestRepository($this->root);
    config()->set('lifna.docker.binary', $this->root . '/docker');
    config()->set('lifna.releases.build.workspace_path', $this->root . '/exports');

    $this->site = Site::factory()->create([
        'type' => 'gitlab',
        'git_provider' => 'gitlab',
        'git_remote_url' => $this->repo['url'],
        'git_token' => BUILD_TEST_TOKEN,
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

test('a release is built from the exact commit and the workspace is removed', function (): void {
    $release = app(ReleaseBuilder::class)->build($this->site, $this->repo['first'], 'main');

    expect($release->status)->toBe('published')
        ->and($release->source_commit)->toBe($this->repo['first'])
        ->and($release->build_finished_at)->not->toBeNull()
        ->and($release->validation)->toBe(['composer_validate' => 'passed'])
        ->and($release->build_log)->toContain('==> Checking out', '==> Installing dependencies', '==> Running validation', '==> Published release');

    $entries = buildTestArchive($release);
    expect($entries)->toContain('web/index.php', 'vendor/autoload.php', 'composer.lock')
        ->and($entries)->not->toContain('.git/');

    $archive = Storage::disk('releases')->path((string) $release->artifact_path);
    $read = new Process(['tar', '-xzOf', $archive, 'web/index.php']);
    $read->run();
    expect($read->getOutput())->toBe('<?php // first');

    expect(glob($this->root . '/volumes/lifna-build-*'))->toBe([])
        ->and(is_dir($this->root . '/exports/' . $release->uid))->toBeFalse();
});

test('only the checkout step ever sees the repository credential, and never in argv', function (): void {
    $release = app(ReleaseBuilder::class)->build($this->site, $this->repo['first']);
    $calls = buildDockerCalls($this->root);
    $withCredential = array_values(array_filter($calls, fn (array $call): bool => $call['credential'] !== null));

    expect($withCredential)->toHaveCount(1)
        ->and(implode(' ', $withCredential[0]['argv']))->toContain('fetch -q --depth 1');

    foreach ($calls as $call) {
        expect(implode(' ', $call['argv']))->not->toContain(BUILD_TEST_TOKEN)
            ->not->toContain('docker.sock')
            ->not->toContain('lifna-net');
    }

    expect((string) $release->build_log)->not->toContain(BUILD_TEST_TOKEN);
});

test('build containers run with resource limits, no capabilities and no Lifna network', function (): void {
    config()->set('lifna.releases.build.cpus', '1.5');
    config()->set('lifna.releases.build.memory', '1g');

    $release = app(ReleaseBuilder::class)->build($this->site, $this->repo['first']);
    $runs = array_filter(buildDockerCalls($this->root), fn (array $call): bool => in_array('--name', $call['argv'], true));

    expect($runs)->not->toBeEmpty();
    foreach ($runs as $call) {
        $argv = implode(' ', $call['argv']);
        expect($argv)->toContain('--name lifna-build-' . $release->uid, '--cpus 1.5', '--memory 1g', '--pids-limit 1024', '--cap-drop ALL', '--security-opt no-new-privileges', '--network bridge', '-u www-data');
    }
});

test('an unknown commit fails the build without leaking the credential', function (): void {
    expect(fn (): Release => app(ReleaseBuilder::class)->build($this->site, str_repeat('a', 40)))
        ->toThrow(ReleaseArtifactException::class, 'Checking out');

    $release = Release::query()->sole();
    expect($release->status)->toBe('failed')
        ->and((string) $release->failure_reason)->not->toContain(BUILD_TEST_TOKEN)
        ->and((string) $release->build_log)->not->toContain(BUILD_TEST_TOKEN)
        ->and(glob($this->root . '/volumes/lifna-build-*'))->toBe([])
        ->and(Storage::disk('releases')->allFiles())->toBe([]);
});

test('a failed dependency install fails the build and cleans up', function (): void {
    touch($this->root . '/fail-composer');

    expect(fn (): Release => app(ReleaseBuilder::class)->build($this->site, $this->repo['first']))
        ->toThrow(ReleaseArtifactException::class, 'Installing dependencies failed.');

    $release = Release::query()->sole();
    expect($release->status)->toBe('failed')
        ->and($release->build_log)->toContain('Your requirements could not be resolved')
        ->and(glob($this->root . '/volumes/lifna-build-*'))->toBe([])
        ->and(is_dir($this->root . '/exports/' . $release->uid))->toBeFalse();
});

test('site-wide build steps for the target environment type run, and a failing one fails the build', function (): void {
    $this->site->update(['build_steps' => [
        'production' => "# assets\nmkdir -p web/themes/dist && echo built > web/themes/dist/app.css",
        'preview' => 'exit 1',
    ]]);

    $release = app(ReleaseBuilder::class)->build($this->site, $this->repo['first']);
    expect(buildTestArchive($release))->toContain('web/themes/dist/app.css')
        ->and($release->build_log)->toContain('==> Site-wide build step: $ mkdir -p web/themes/dist')
        ->and($release->build_log)->not->toContain('exit 1');

    expect(fn (): Release => app(ReleaseBuilder::class)->build($this->site, $this->repo['first'], environmentType: 'preview'))
        ->toThrow(ReleaseArtifactException::class, 'Site-wide build step: $ exit 1 failed.');
});

test('a cancelled build stops before running anything and is marked cancelled', function (): void {
    $release = $this->site->releases()->create(['source_commit' => $this->repo['first'], 'status' => 'building', 'cancel_requested_at' => now()]);

    expect(fn (): Release => app(ReleaseBuilder::class)->build($this->site, $this->repo['first'], release: $release))
        ->toThrow(ReleaseArtifactException::class, 'Build cancelled.');

    expect($release->fresh()->status)->toBe('cancelled')
        ->and(glob($this->root . '/volumes/lifna-build-*'))->toBe([]);
});

test('cancelling a running build flags it and kills its container', function (): void {
    $release = $this->site->releases()->create(['source_commit' => $this->repo['first'], 'status' => 'building']);

    app(ReleaseBuilder::class)->cancel($release);

    expect($release->fresh()->cancel_requested_at)->not->toBeNull();
    expect(collect(buildDockerCalls($this->root))->pluck('argv')->map(fn (array $argv): string => implode(' ', $argv)))
        ->toContain('rm -f lifna-build-' . $release->uid);
});

test('abandoned builds are failed and leftover workspaces removed after a worker crash', function (): void {
    $stale = $this->site->releases()->create(['source_commit' => $this->repo['first'], 'status' => 'building', 'heartbeat_at' => now()->subHour()]);
    $live = $this->site->releases()->create(['source_commit' => $this->repo['first'], 'status' => 'building', 'heartbeat_at' => now()]);
    $finished = $this->site->releases()->create(['source_commit' => $this->repo['first'], 'status' => 'failed']);

    foreach ([$stale, $live, $finished] as $release) {
        File::ensureDirectoryExists($this->root . '/volumes/lifna-build-' . $release->uid);
        File::ensureDirectoryExists($this->root . '/exports/' . $release->uid);
    }

    $result = app(ReleaseBuilder::class)->reapAbandoned(30);

    expect($result)->toBe(['abandoned' => 1, 'removed' => 1])
        ->and($stale->fresh()->status)->toBe('failed')
        ->and($stale->fresh()->failure_reason)->toContain('abandoned')
        ->and($live->fresh()->status)->toBe('building')
        ->and(is_dir($this->root . '/volumes/lifna-build-' . $stale->uid))->toBeFalse()
        ->and(is_dir($this->root . '/exports/' . $stale->uid))->toBeFalse()
        ->and(is_dir($this->root . '/volumes/lifna-build-' . $finished->uid))->toBeFalse()
        ->and(is_dir($this->root . '/exports/' . $finished->uid))->toBeFalse()
        ->and(is_dir($this->root . '/volumes/lifna-build-' . $live->uid))->toBeTrue();
});

test('the reap command reports what it cleaned up', function (): void {
    $this->artisan('lifna:reap-release-builds')
        ->expectsOutputToContain('Abandoned 0 build(s)')
        ->assertSuccessful();
});

test('the build job runs pending builds and ignores finished ones', function (): void {
    $release = $this->site->releases()->create(['source_commit' => $this->repo['first'], 'source_ref' => 'main', 'status' => 'building']);
    $done = $this->site->releases()->create(['source_commit' => $this->repo['first'], 'status' => 'failed']);

    (new BuildReleaseJob($release->id))->handle(app(ReleaseBuilder::class));
    (new BuildReleaseJob($done->id))->handle(app(ReleaseBuilder::class));

    expect($release->fresh()->status)->toBe('published')
        ->and($done->fresh()->status)->toBe('failed')
        ->and((new BuildReleaseJob($release->id))->queue)->toBe('builds');
});

test('the build command refuses to run while artifact deploys are off', function (): void {
    config()->set('lifna.releases.enabled', false);

    $this->artisan('lifna:build-release', ['site' => $this->site->slug, 'commit' => $this->repo['first']])
        ->expectsOutputToContain('Artifact deploys are off')
        ->assertFailed();

    expect(Release::query()->count())->toBe(0);
});

test('the build command publishes a release when enabled', function (): void {
    config()->set('lifna.releases.enabled', true);

    $this->artisan('lifna:build-release', ['site' => $this->site->slug, 'commit' => $this->repo['second'], '--ref' => 'main'])
        ->expectsOutputToContain('Published release')
        ->assertSuccessful();

    expect(Release::query()->sole()->source_commit)->toBe($this->repo['second']);
});

test('a branch resolves to its current commit without the credential reaching argv', function (): void {
    $commit = app(ReleaseBuilder::class)->resolveCommit($this->site, 'main');

    $call = collect(buildDockerCalls($this->root))->first(fn (array $call): bool => in_array('ls-remote', $call['argv'], true));
    expect($commit)->toBe($this->repo['second'])
        ->and($call['credential'])->toContain('Authorization: Basic')
        ->and(implode(' ', $call['argv']))->not->toContain(BUILD_TEST_TOKEN)
        ->and($call['argv'])->toContain('--cap-drop');
});

test('a full commit SHA resolves to itself and bad branch names are refused', function (): void {
    $builder = app(ReleaseBuilder::class);

    expect($builder->resolveCommit($this->site, strtoupper((string) $this->repo['first'])))->toBe($this->repo['first'])
        ->and(fn (): string => $builder->resolveCommit($this->site, '--upload-pack=evil'))->toThrow(ReleaseArtifactException::class, 'not a valid branch name')
        ->and(fn (): string => $builder->resolveCommit($this->site, 'missing-branch'))->toThrow(ReleaseArtifactException::class, 'Could not find branch missing-branch')
        ->and(buildDockerCalls($this->root))->toHaveCount(1);
});

test('built releases record the environment type they were built for', function (): void {
    $release = app(ReleaseBuilder::class)->build($this->site, $this->repo['second'], 'main', 'staging');

    expect($release->provenance['environment_type'])->toBe('staging');
});

test('an environment\'s build commands replace the default install and are fingerprinted in the signed manifest', function (): void {
    $commands = "# theme\nmkdir -p web/themes/dist\necho built > web/themes/dist/app.css";

    $release = app(ReleaseBuilder::class)->build($this->site, $this->repo['first'], buildCommands: $commands);

    expect(buildTestArchive($release))->toContain('web/themes/dist/app.css')
        ->and($release->build_log)->toContain('==> $ mkdir -p web/themes/dist')
        ->and($release->build_log)->not->toContain('==> Installing dependencies')
        ->and($release->build_log)->not->toContain('# theme')
        ->and($release->provenance['build_commands'])->toBe('sha256:' . hash('sha256', $commands));

    $default = app(ReleaseBuilder::class)->build($this->site, $this->repo['first']);
    expect($default->build_log)->toContain('==> Installing dependencies')
        ->and($default->provenance['build_commands'])->toBeNull();
});

test('a release records the PHP version it was built on, so it is only reused on that version', function (): void {
    $release = app(ReleaseBuilder::class)->build($this->site, $this->repo['first'], 'main', phpVersion: '8.5');

    expect($release->provenance['php_version'])->toBe('8.5');
});
