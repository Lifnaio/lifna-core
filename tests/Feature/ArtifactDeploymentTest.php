<?php

use App\Exceptions\ReleaseArtifactException;
use App\Models\Environment;
use App\Models\Release;
use App\Models\Site;
use App\Services\DeploymentService;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\ReleaseArtifactService;
use App\Services\ReleaseBuilder;
use App\Services\ReleaseSigner;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

const ARTIFACT_DEPLOY_COMMIT = 'abcdefabcdefabcdefabcdefabcdefabcdefabcd';

/** @param  array<string, string>  $files */
function artifactDeployTree(string $root, array $files): void
{
    foreach ($files as $path => $contents) {
        File::ensureDirectoryExists(dirname($root . '/' . $path));
        file_put_contents($root . '/' . $path, $contents);
    }
}

/** @param  array<string, string>  $files */
function artifactDeployArchive(string $root, array $files): string
{
    artifactDeployTree($root . '/src', $files);
    (new Process(['tar', '-czf', $root . '/release.tar.gz', '-C', $root . '/src', '.']))->mustRun();

    return $root . '/release.tar.gz';
}

/** A `docker exec -i` stand-in that runs the command on the host with /var/www/html mapped to $live. */
function artifactDeployDocker(string $root, string $live): string
{
    file_put_contents($root . '/docker', <<<PHP
#!/usr/bin/env php
<?php
\$args = array_slice(\$argv, 1);
file_put_contents('{$root}/calls.jsonl', json_encode(\$args) . "\\n", FILE_APPEND);
\$i = array_search('sh', \$args, true);
\$command = array_map(fn (\$a) => str_replace('/var/www/html', '{$live}', \$a), array_slice(\$args, \$i));
\$proc = proc_open(\$command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], \$pipes);
exit(proc_close(\$proc));
PHP);
    chmod($root . '/docker', 0755);

    return $root . '/docker';
}

function artifactDeployRelease(Site $site, string $root): Release
{
    artifactDeployTree($root . '/build', [
        'composer.json' => json_encode(['require' => ['php' => '^8.3']]),
        'web/index.php' => '<?php // release',
        'vendor/autoload.php' => '<?php // autoload',
    ]);

    $release = app(ReleaseArtifactService::class)->package($site, $root . '/build', ['commit' => ARTIFACT_DEPLOY_COMMIT, 'ref' => 'main']);
    $release->update(['provenance' => [...($release->provenance ?? []), 'environment_type' => 'production']]);

    return $release->refresh();
}

/** Records which provisioning calls a deploy makes. */
function artifactDeployProvisioner(bool $activationSucceeds = true): MockSiteProvisioningService
{
    return new class($activationSucceeds) extends MockSiteProvisioningService
    {
        /** @var list<string> */
        public array $calls = [];

        public function __construct(private readonly bool $activationSucceeds) {}

        public function activateRelease(Environment $env, string $archivePath): array
        {
            $this->calls[] = 'activate:' . (is_file($archivePath) ? 'file' : 'missing');

            return $this->activationSucceeds
                ? ['success' => true, 'output' => 'Release activated.', 'exit_code' => 0]
                : ['success' => false, 'output' => 'Could not move the release into place. The previous code was put back.', 'exit_code' => 1];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->calls[] = 'git:' . implode(' ', $args);

            return parent::runGitCommand($env, $args);
        }

        public function runComposerInstall(Environment $env): array
        {
            $this->calls[] = 'composer';

            return parent::runComposerInstall($env);
        }

        public function runBuildCommand(Environment $env, string $command): array
        {
            $this->calls[] = 'build:' . $command;

            return parent::runBuildCommand($env, $command);
        }
    };
}

beforeEach(function (): void {
    Storage::fake('releases');
    config()->set('lifna.releases.disk', 'releases');
    config()->set('lifna.releases.enabled', true);
    config()->set('lifna.releases.signing_key', ReleaseSigner::generateKeyPair()['secret']);

    $this->root = storage_path('framework/testing/artifact-deploy-' . Str::random(8));
    File::ensureDirectoryExists($this->root);
    config()->set('lifna.releases.build.workspace_path', $this->root . '/exports');
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

test('activating a release replaces the code but keeps uploads, local settings, data and the old checkout', function (): void {
    $live = $this->root . '/live';
    artifactDeployTree($live, [
        'composer.json' => '{"old": true}',
        'web/index.php' => '<?php // old',
        'web/core/old.php' => '<?php // removed upstream',
        'web/sites/default/settings.php' => '<?php // live settings',
        'web/sites/default/lifna.settings.php' => '<?php // managed',
        'web/sites/default/settings.local.php' => '<?php // local',
        'web/sites/default/files/upload.jpg' => 'jpeg',
        'db/drupal.sqlite' => 'sqlite',
        '.git/config' => '[core]',
        '.env' => 'KEEP=1',
        '.lifna-install-pending' => '1',
    ]);
    $archive = artifactDeployArchive($this->root, [
        'composer.json' => '{"new": true}',
        'web/index.php' => '<?php // new',
        'web/sites/default/settings.php' => '<?php // release settings',
        'vendor/autoload.php' => '<?php',
    ]);
    config()->set('lifna.docker.binary', artifactDeployDocker($this->root, $live));

    $env = Environment::factory()->for(Site::factory()->create(['slug' => 'shop']))->create(['slug' => 'live']);
    $result = (new RealSiteProvisioningService)->activateRelease($env, $archive);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($live . '/web/index.php'))->toBe('<?php // new')
        ->and(file_get_contents($live . '/composer.json'))->toBe('{"new": true}')
        ->and(file_exists($live . '/vendor/autoload.php'))->toBeTrue()
        ->and(file_exists($live . '/web/core/old.php'))->toBeFalse()
        ->and(file_get_contents($live . '/web/sites/default/settings.php'))->toBe('<?php // release settings')
        ->and(file_get_contents($live . '/web/sites/default/lifna.settings.php'))->toBe('<?php // managed')
        ->and(file_get_contents($live . '/web/sites/default/settings.local.php'))->toBe('<?php // local')
        ->and(file_get_contents($live . '/web/sites/default/files/upload.jpg'))->toBe('jpeg')
        ->and(file_get_contents($live . '/db/drupal.sqlite'))->toBe('sqlite')
        ->and(file_get_contents($live . '/.git/config'))->toBe('[core]')
        ->and(file_get_contents($live . '/.env'))->toBe('KEEP=1')
        ->and(file_exists($live . '/.lifna-install-pending'))->toBeTrue()
        ->and(file_exists($live . '/.lifna-release-previous'))->toBeFalse()
        ->and(file_exists($live . '/.lifna-release-incoming'))->toBeFalse();

    $call = json_decode(trim((string) file_get_contents($this->root . '/calls.jsonl')), true);
    expect($call)->toContain('lifna-shop-live')
        ->and($call)->toContain('-i');
});

test('a release without settings keeps the live settings.php', function (): void {
    $live = $this->root . '/live';
    artifactDeployTree($live, ['web/index.php' => 'old', 'web/sites/default/settings.php' => '<?php // live settings']);
    $archive = artifactDeployArchive($this->root, ['composer.json' => '{}', 'web/index.php' => 'new']);
    config()->set('lifna.docker.binary', artifactDeployDocker($this->root, $live));

    $env = Environment::factory()->for(Site::factory()->create())->create();
    $result = (new RealSiteProvisioningService)->activateRelease($env, $archive);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($live . '/web/sites/default/settings.php'))->toBe('<?php // live settings');
});

test('an archive that is not a Drupal codebase is refused and the live code is untouched', function (): void {
    $live = $this->root . '/live';
    artifactDeployTree($live, ['composer.json' => 'old', 'web/index.php' => 'old']);
    $archive = artifactDeployArchive($this->root, ['README.md' => 'nothing to run']);
    config()->set('lifna.docker.binary', artifactDeployDocker($this->root, $live));

    $env = Environment::factory()->for(Site::factory()->create())->create();
    $result = (new RealSiteProvisioningService)->activateRelease($env, $archive);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('Nothing changed')
        ->and(file_get_contents($live . '/web/index.php'))->toBe('old')
        ->and(file_exists($live . '/README.md'))->toBeFalse()
        ->and(file_exists($live . '/.lifna-release-incoming'))->toBeFalse();
});

test('activation stops when an earlier activation left the old tree behind', function (): void {
    $live = $this->root . '/live';
    artifactDeployTree($live, ['web/index.php' => 'current', '.lifna-release-previous/web/sites/default/files/a.jpg' => 'jpeg']);
    $archive = artifactDeployArchive($this->root, ['composer.json' => '{}', 'web/index.php' => 'new']);
    config()->set('lifna.docker.binary', artifactDeployDocker($this->root, $live));

    $env = Environment::factory()->for(Site::factory()->create())->create();
    $result = (new RealSiteProvisioningService)->activateRelease($env, $archive);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('did not finish')
        ->and(file_get_contents($live . '/web/index.php'))->toBe('current')
        ->and(file_get_contents($live . '/.lifna-release-previous/web/sites/default/files/a.jpg'))->toBe('jpeg');
});

test('an artifact deploy activates the release for the commit and skips git, composer and build commands', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/shop.git']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'status' => 'active', 'branch' => 'main', 'deploy_strategy' => 'artifact']);
    $site->update(['build_steps' => ['production' => 'npm run build']]);
    $release = artifactDeployRelease($site, $this->root);

    $provisioner = artifactDeployProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $this->mock(ReleaseBuilder::class, function ($mock): void {
        $mock->shouldReceive('resolveCommit')->once()->with(Mockery::type(Site::class), 'main')->andReturn(ARTIFACT_DEPLOY_COMMIT);
        $mock->shouldNotReceive('build');
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($deployment->release_id)->toBe($release->id)
        ->and($deployment->commit_hash)->toBe(ARTIFACT_DEPLOY_COMMIT)
        ->and($env->refresh()->current_release_id)->toBe($release->id)
        ->and($provisioner->calls)->toBe(['activate:file'])
        ->and($deployment->log)->toContain("Reusing release {$release->uid}");
    expect(collect($deployment->steps)->firstWhere('step', 'composer_install')['status'])->toBe('skipped');
});

test('an artifact deploy builds a release when none exists for the commit', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/shop.git']);
    $env = Environment::factory()->for($site)->create(['type' => 'staging', 'status' => 'active', 'branch' => 'develop', 'deploy_strategy' => 'artifact']);
    $release = artifactDeployRelease($site, $this->root);

    app()->instance(SiteProvisioningService::class, artifactDeployProvisioner());
    $this->mock(ReleaseBuilder::class, function ($mock) use ($release): void {
        $mock->shouldReceive('resolveCommit')->andReturn(ARTIFACT_DEPLOY_COMMIT);
        $mock->shouldReceive('build')->once()->with(Mockery::type(Site::class), ARTIFACT_DEPLOY_COMMIT, 'develop', 'staging', null, null, '8.4')->andReturn($release);
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'develop');

    expect($deployment->status)->toBe('success')
        ->and($deployment->release_id)->toBe($release->id)
        ->and($deployment->log)->toContain('Building release from ' . ARTIFACT_DEPLOY_COMMIT);
});

test('a failed release build fails the deploy before anything on the environment changes', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/shop.git']);
    $env = Environment::factory()->for($site)->create(['status' => 'active', 'branch' => 'main', 'deploy_strategy' => 'artifact']);

    $provisioner = artifactDeployProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $this->mock(ReleaseBuilder::class, function ($mock): void {
        $mock->shouldReceive('resolveCommit')->andReturn(ARTIFACT_DEPLOY_COMMIT);
        $mock->shouldReceive('build')->andThrow(new ReleaseArtifactException('Installing dependencies failed.'));
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('Installing dependencies failed.')
        ->and($provisioner->calls)->toBe([])
        ->and($env->refresh()->status)->toBe('failed');
});

test('a failed activation fails the deploy and keeps the previous release recorded', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/shop.git']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'status' => 'active', 'branch' => 'main', 'deploy_strategy' => 'artifact']);
    $previous = Release::factory()->for($site)->create();
    $env->update(['current_release_id' => $previous->id]);
    artifactDeployRelease($site, $this->root);

    app()->instance(SiteProvisioningService::class, artifactDeployProvisioner(activationSucceeds: false));
    $this->mock(ReleaseBuilder::class, fn ($mock) => $mock->shouldReceive('resolveCommit')->andReturn(ARTIFACT_DEPLOY_COMMIT));

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('previous code was put back')
        ->and($env->refresh()->current_release_id)->toBe($previous->id);
});

test('a tampered release is never handed to the environment', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/shop.git']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'status' => 'active', 'branch' => 'main', 'deploy_strategy' => 'artifact']);
    $release = artifactDeployRelease($site, $this->root);
    Storage::disk('releases')->put((string) $release->artifact_path, 'tampered');

    $provisioner = artifactDeployProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $this->mock(ReleaseBuilder::class, fn ($mock) => $mock->shouldReceive('resolveCommit')->andReturn(ARTIFACT_DEPLOY_COMMIT));

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('does not match its recorded digest')
        ->and($provisioner->calls)->toBe([]);
});

test('git deploys stay the default and clear the recorded release', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->for($site)->create(['status' => 'active', 'branch' => 'main']);
    $env->update(['current_release_id' => Release::factory()->for($site)->create()->id]);

    $provisioner = artifactDeployProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);

    $deployment = app(DeploymentService::class)->deploy($site, $env->refresh(), 'main');

    expect($env->usesArtifactDeploys())->toBeFalse()
        ->and($deployment->status)->toBe('success')
        ->and($deployment->release_id)->toBeNull()
        ->and($env->refresh()->current_release_id)->toBeNull()
        ->and($provisioner->calls)->toContain('composer');
});

test('switching artifact deploys off sends artifact environments back to Git deploys', function (): void {
    config()->set('lifna.releases.enabled', false);
    $site = Site::factory()->create();
    $env = Environment::factory()->for($site)->create(['status' => 'active', 'branch' => 'main', 'deploy_strategy' => 'artifact']);

    $provisioner = artifactDeployProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $this->mock(ReleaseBuilder::class, fn ($mock) => $mock->shouldNotReceive('resolveCommit'));

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($deployment->release_id)->toBeNull()
        ->and($deployment->log)->toContain('deploying from Git')
        ->and($provisioner->calls)->toContain('composer')
        ->and($provisioner->calls)->not->toContain('activate:file');
});

test('the deploy strategy command shows and changes an environment\'s strategy', function (): void {
    $site = Site::factory()->create(['slug' => 'shop']);
    $env = Environment::factory()->for($site)->create(['slug' => 'live']);

    $this->artisan('lifna:deploy-strategy', ['site' => 'shop', 'environment' => 'live'])
        ->expectsOutputToContain('shop/live deploys from git')
        ->assertSuccessful();

    $this->artisan('lifna:deploy-strategy', ['site' => 'shop', 'environment' => 'live', 'strategy' => 'artifact'])
        ->expectsOutputToContain('shop/live now deploys from artifact')
        ->assertSuccessful();
    expect($env->refresh()->deploy_strategy)->toBe('artifact');

    $this->artisan('lifna:deploy-strategy', ['site' => 'shop', 'environment' => 'live', 'strategy' => 'ftp'])->assertFailed();

    config()->set('lifna.releases.enabled', false);
    $env->update(['deploy_strategy' => 'git']);
    $this->artisan('lifna:deploy-strategy', ['site' => 'shop', 'environment' => 'live', 'strategy' => 'artifact'])
        ->expectsOutputToContain('Artifact deploys are off')
        ->assertFailed();
    expect($env->refresh()->deploy_strategy)->toBe('git');
});

test('a release built with other build commands is not reused, and the environment\'s commands go to the build', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/shop.git']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'status' => 'active', 'branch' => 'main', 'deploy_strategy' => 'artifact', 'build_commands' => "composer install --no-dev\nnpm run build"]);
    $stale = artifactDeployRelease($site, $this->root);

    app()->instance(SiteProvisioningService::class, artifactDeployProvisioner());
    $this->mock(ReleaseBuilder::class, function ($mock) use ($stale): void {
        $mock->shouldReceive('resolveCommit')->andReturn(ARTIFACT_DEPLOY_COMMIT);
        $mock->shouldReceive('build')->once()->with(Mockery::type(Site::class), ARTIFACT_DEPLOY_COMMIT, 'main', 'production', null, "composer install --no-dev\nnpm run build", '8.4')->andReturn($stale);
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($deployment->log)->toContain('Building release from');
});

test('a release built on another PHP version is not reused', function (): void {
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/shop.git', 'php_version' => '8.4']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'status' => 'active', 'branch' => 'main', 'deploy_strategy' => 'artifact', 'php_version' => '8.5']);
    $stale = artifactDeployRelease($site, $this->root);
    $stale->update(['provenance' => [...($stale->provenance ?? []), 'environment_type' => 'production', 'php_version' => '8.4']]);

    app()->instance(SiteProvisioningService::class, artifactDeployProvisioner());
    $this->mock(ReleaseBuilder::class, function ($mock) use ($stale): void {
        $mock->shouldReceive('resolveCommit')->andReturn(ARTIFACT_DEPLOY_COMMIT);
        $mock->shouldReceive('build')->once()->with(Mockery::type(Site::class), ARTIFACT_DEPLOY_COMMIT, 'main', 'production', null, null, '8.5')->andReturn($stale);
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->log)->toContain('Building release from');
});
