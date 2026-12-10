<?php

use App\Exceptions\ReleaseArtifactException;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Release;
use App\Models\Site;
use App\Services\ReleaseArtifactService;
use App\Services\ReleaseRetentionService;
use App\Services\ReleaseSigner;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

const RELEASE_TEST_COMMIT = '0123456789abcdef0123456789abcdef01234567';

beforeEach(function (): void {
    Storage::fake('releases');
    config()->set('lifna.releases.disk', 'releases');
    config()->set('lifna.releases.signing_key', ReleaseSigner::generateKeyPair()['secret']);
    config()->set('lifna.releases.previous_public_keys', '');

    $this->workspace = sys_get_temp_dir() . '/lifna-release-test-' . Str::random(8);
    releaseTestWorkspace($this->workspace);
});

afterEach(function (): void {
    exec('rm -rf ' . escapeshellarg((string) $this->workspace));
    Str::createUlidsNormally();
});

function releaseTestWorkspace(string $root): void
{
    $files = [
        'composer.json' => json_encode(['require' => ['php' => '^8.3', 'ext-gd' => '*', 'drupal/core-recommended' => '^11.1']]),
        'composer.lock' => json_encode([
            'packages' => [['name' => 'drupal/core', 'version' => '11.1.0'], ['name' => 'drush/drush', 'version' => '13.3.0']],
            'packages-dev' => [],
            'platform' => ['php' => '^8.3'],
        ]),
        'web/index.php' => '<?php // Drupal front controller',
        'web/modules/custom/shop/shop.module' => '<?php function shop_help() {}',
        'web/sites/default/settings.php' => "<?php\n\$settings['hash_salt'] = 'x';\nif (file_exists(__DIR__ . '/lifna.settings.php')) { include __DIR__ . '/lifna.settings.php'; }\n",
        'web/sites/default/settings.local.php' => "<?php \$databases['default']['default'] = ['password' => 'hunter2'];",
        'web/sites/default/lifna.settings.php' => '<?php // runtime only',
        'web/sites/default/files/upload.jpg' => 'jpeg bytes',
        'vendor/autoload.php' => '<?php // autoload',
        'vendor/composer/ca-bundle/res/cacert.pem' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n",
        'vendor/drush/drush/drush.php' => '<?php // drush',
        '.git/config' => "[remote \"origin\"]\n\turl = https://oauth2:secret-build-token@github.com/acme/site.git\n",
        '.env' => 'DB_PASSWORD=hunter2',
        '.env.example' => 'DB_PASSWORD=',
        'auth.json' => '{"github-oauth": {"github.com": "abc"}}',
        'db/drupal.sqlite' => 'sqlite',
        'node_modules/left-pad/index.js' => 'module.exports = 1',
        'deploy.key' => 'not shipped',
        'backup.sql.gz' => 'dump',
    ];

    foreach ($files as $path => $contents) {
        @mkdir(dirname($root . '/' . $path), 0755, true);
        file_put_contents($root . '/' . $path, $contents);
    }

    @mkdir($root . '/vendor/bin', 0755, true);
    symlink('../drush/drush/drush.php', $root . '/vendor/bin/drush');
}

function releaseTestPackage(Site $site, string $workspace, array $knownSecrets = []): Release
{
    return app(ReleaseArtifactService::class)->package($site, $workspace, [
        'commit' => RELEASE_TEST_COMMIT,
        'ref' => 'main',
        'repository' => 'https://oauth2:secret-build-token@github.com/acme/site.git',
        'validation' => ['composer_validate' => 'passed'],
    ], $knownSecrets);
}

/** @return list<string> */
function releaseTestArchiveEntries(Release $release): array
{
    exec('tar -tzf ' . escapeshellarg(Storage::disk('releases')->path((string) $release->artifact_path)), $entries);

    return $entries;
}

test('a build workspace is packaged into a signed release with its metadata', function (): void {
    $site = Site::factory()->create();

    $release = releaseTestPackage($site, $this->workspace);

    expect($release->status)->toBe('published')
        ->and($release->source_commit)->toBe(RELEASE_TEST_COMMIT)
        ->and($release->source_ref)->toBe('main')
        ->and($release->source_repository)->toBe('https://github.com/acme/site.git')
        ->and($release->artifact_digest)->toStartWith('sha256:')
        ->and($release->artifact_size)->toBeGreaterThan(0)
        ->and($release->runtime)->toBe(['php' => '^8.3', 'extensions' => ['gd']])
        ->and($release->dependencies)->toBe(['drupal/core' => '11.1.0', 'drush/drush' => '13.3.0'])
        ->and($release->signing_key_id)->toBe(app(ReleaseSigner::class)->currentKeyId())
        ->and($release->artifact_path)->toBe("releases/{$site->id}/{$release->uid}.tar.gz");

    Storage::disk('releases')->assertExists([(string) $release->artifact_path, (string) $release->manifestPath(), (string) $release->signaturePath()]);

    $manifest = json_decode((string) Storage::disk('releases')->get((string) $release->manifestPath()), true);
    expect($manifest['site_id'])->toBe($site->id)
        ->and($manifest['source']['commit'])->toBe(RELEASE_TEST_COMMIT)
        ->and($manifest['artifact']['digest'])->toBe($release->artifact_digest)
        ->and($manifest['validation'])->toBe(['composer_validate' => 'passed']);

    expect(is_dir(storage_path('app/release-builds/' . $release->uid)))->toBeFalse();
});

test('release archives exclude git history, credentials, environment files and site data', function (): void {
    $release = releaseTestPackage(Site::factory()->create(), $this->workspace);
    $entries = releaseTestArchiveEntries($release);

    expect($entries)->toContain('web/index.php', 'web/modules/custom/shop/shop.module', 'web/sites/default/settings.php', 'vendor/autoload.php', 'vendor/bin/drush', 'vendor/composer/ca-bundle/res/cacert.pem', '.env.example', 'composer.lock');

    foreach (['.git/config', '.env', 'auth.json', 'db/drupal.sqlite', 'web/sites/default/files/upload.jpg', 'web/sites/default/settings.local.php', 'web/sites/default/lifna.settings.php', 'node_modules/left-pad/index.js', 'deploy.key', 'backup.sql.gz'] as $forbidden) {
        expect($entries)->not->toContain($forbidden);
    }
    expect(implode("\n", $entries))->not->toContain('.git/');

    $manifest = (string) Storage::disk('releases')->get((string) $release->manifestPath());
    expect($manifest)->not->toContain('secret-build-token')
        ->and(json_decode($manifest, true)['excluded'])->toContain('.git/', '.env', 'auth.json', 'web/sites/default/files/');
});

test('a committed token blocks publishing and leaves no artifact or workspace behind', function (): void {
    file_put_contents($this->workspace . '/web/modules/custom/shop/shop.module', '<?php $token = "ghp_' . str_repeat('a', 36) . '";');
    $site = Site::factory()->create();

    expect(fn (): Release => releaseTestPackage($site, $this->workspace))
        ->toThrow(ReleaseArtifactException::class, 'Possible GitHub token found in web/modules/custom/shop/shop.module');

    $release = Release::query()->sole();
    expect($release->status)->toBe('failed')
        ->and($release->failure_reason)->not->toContain('ghp_')
        ->and(Storage::disk('releases')->allFiles())->toBe([])
        ->and(is_dir(storage_path('app/release-builds/' . $release->uid)))->toBeFalse();
});

test('the build credential is rejected anywhere in the artifact, including vendor code', function (): void {
    file_put_contents($this->workspace . '/vendor/autoload.php', '<?php // leaked secret-build-token');

    expect(fn (): Release => releaseTestPackage(Site::factory()->create(), $this->workspace, ['secret-build-token']))
        ->toThrow(ReleaseArtifactException::class, 'Build credential found in vendor/autoload.php');

    expect(Release::query()->sole()->failure_reason)->not->toContain('secret-build-token');
});

test('a hard-coded database password in settings.php blocks publishing', function (): void {
    file_put_contents($this->workspace . '/web/sites/default/settings.php', "<?php \$databases['default']['default'] = ['password' => 'hunter2'];");

    expect(fn (): Release => releaseTestPackage(Site::factory()->create(), $this->workspace))
        ->toThrow(ReleaseArtifactException::class, 'Hard-coded database password found in web/sites/default/settings.php');
});

test('symlinks that escape the workspace are rejected', function (): void {
    symlink('/etc/passwd', $this->workspace . '/web/passwd');

    expect(fn (): Release => releaseTestPackage(Site::factory()->create(), $this->workspace))
        ->toThrow(ReleaseArtifactException::class, 'Symlink web/passwd points outside the release.');
});

test('a release needs the full commit SHA', function (): void {
    expect(fn () => app(ReleaseArtifactService::class)->package(Site::factory()->create(), $this->workspace, ['commit' => 'main']))
        ->toThrow(ReleaseArtifactException::class, 'full source commit SHA');

    expect(Release::query()->count())->toBe(0);
});

test('published release objects are never overwritten', function (): void {
    $ulid = new Ulid;
    Str::createUlidsUsing(fn (): Ulid => $ulid);
    $site = Site::factory()->create();
    $uid = strtolower((string) $ulid);
    Storage::disk('releases')->put("releases/{$site->id}/{$uid}.tar.gz", 'existing');

    expect(fn (): Release => releaseTestPackage($site, $this->workspace))
        ->toThrow(ReleaseArtifactException::class, 'Refusing to overwrite');

    expect(Storage::disk('releases')->get("releases/{$site->id}/{$uid}.tar.gz"))->toBe('existing');
});

test('a release is verified and fetched for deployment without any Git provider access', function (): void {
    Http::preventStrayRequests();
    $site = Site::factory()->create(['type' => 'github', 'git_remote_url' => null, 'git_token' => null]);
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $release = releaseTestPackage($site, $this->workspace);
    $download = sys_get_temp_dir() . '/lifna-release-download-' . Str::random(6);

    $path = app(ReleaseArtifactService::class)->fetchVerified($release, $environment, $download);

    expect('sha256:' . hash_file('sha256', $path))->toBe($release->artifact_digest);
    exec('rm -rf ' . escapeshellarg($download));
});

test('a tampered archive is rejected and its download removed', function (): void {
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $release = releaseTestPackage($site, $this->workspace);
    $disk = Storage::disk('releases');
    $disk->put((string) $release->artifact_path, $disk->get((string) $release->artifact_path) . 'x');
    $download = sys_get_temp_dir() . '/lifna-release-download-' . Str::random(6);

    expect(fn () => app(ReleaseArtifactService::class)->fetchVerified($release, $environment, $download))
        ->toThrow(ReleaseArtifactException::class, 'does not match its recorded digest');

    expect(glob($download . '/*'))->toBe([]);
    exec('rm -rf ' . escapeshellarg($download));
});

test('a tampered manifest fails signature verification', function (): void {
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $release = releaseTestPackage($site, $this->workspace);
    $disk = Storage::disk('releases');
    $disk->put((string) $release->manifestPath(), str_replace('"main"', '"hotfix"', (string) $disk->get((string) $release->manifestPath())));

    expect(fn () => app(ReleaseArtifactService::class)->fetchVerified($release, $environment, sys_get_temp_dir()))
        ->toThrow(ReleaseArtifactException::class, 'failed signature verification');
});

test('a release signed by an untrusted key is rejected', function (): void {
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $release = releaseTestPackage($site, $this->workspace);

    config()->set('lifna.releases.signing_key', ReleaseSigner::generateKeyPair()['secret']);

    expect(fn () => app(ReleaseArtifactService::class)->fetchVerified($release, $environment, sys_get_temp_dir()))
        ->toThrow(ReleaseArtifactException::class, 'failed signature verification');
});

test('releases signed before a key rotation still verify with the previous public key', function (): void {
    $old = ReleaseSigner::generateKeyPair();
    config()->set('lifna.releases.signing_key', $old['secret']);
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $release = releaseTestPackage($site, $this->workspace);
    $download = sys_get_temp_dir() . '/lifna-release-download-' . Str::random(6);

    config()->set('lifna.releases.signing_key', ReleaseSigner::generateKeyPair()['secret']);
    config()->set('lifna.releases.previous_public_keys', $old['key_id'] . ':' . $old['public']);

    expect(app(ReleaseArtifactService::class)->fetchVerified($release, $environment, $download))->toBeFile();
    exec('rm -rf ' . escapeshellarg($download));
});

test('a release cannot be deployed to another site\'s environment', function (): void {
    $release = releaseTestPackage(Site::factory()->create(), $this->workspace);
    $otherEnvironment = Environment::factory()->create(['site_id' => Site::factory()->create()->id]);

    expect(fn () => app(ReleaseArtifactService::class)->fetchVerified($release, $otherEnvironment, sys_get_temp_dir()))
        ->toThrow(ReleaseArtifactException::class, 'does not belong to this site');
});

test('a manifest moved to another site\'s release record is rejected', function (): void {
    $siteA = Site::factory()->create();
    $siteB = Site::factory()->create();
    $releaseA = releaseTestPackage($siteA, $this->workspace);
    // Simulate a database tamper that reassigns site A's artifact to site B.
    $releaseA->update(['site_id' => $siteB->id]);
    $environmentB = Environment::factory()->create(['site_id' => $siteB->id]);

    expect(fn () => app(ReleaseArtifactService::class)->fetchVerified($releaseA->refresh(), $environmentB, sys_get_temp_dir()))
        ->toThrow(ReleaseArtifactException::class, 'manifest does not match the release record (site_id)');
});

test('expired releases cannot be fetched', function (): void {
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $release = releaseTestPackage($site, $this->workspace);
    $release->update(['status' => 'expired']);

    expect(fn () => app(ReleaseArtifactService::class)->fetchVerified($release, $environment, sys_get_temp_dir()))
        ->toThrow(ReleaseArtifactException::class, 'is not available for deployment');
});

test('retention keeps the newest releases per site and never expires live or in-flight ones', function (): void {
    config()->set('lifna.releases.keep_per_site', 2);
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $disk = Storage::disk('releases');

    $releases = collect(range(1, 5))->map(function (int $i) use ($site, $disk): Release {
        $release = Release::factory()->create([
            'site_id' => $site->id,
            'published_at' => now()->subDays(10 - $i),
            'artifact_path' => "releases/{$site->id}/r{$i}.tar.gz",
            'artifact_digest' => 'sha256:x',
        ]);
        $disk->put((string) $release->artifact_path, 'archive');
        $disk->put((string) $release->manifestPath(), '{}');
        $disk->put((string) $release->signaturePath(), 'sig');

        return $release;
    });

    // Oldest release is what production runs; the second-oldest is queued to deploy.
    Deployment::create(['site_id' => $site->id, 'environment_id' => $environment->id, 'branch' => 'main', 'status' => 'success', 'release_id' => $releases[0]->id]);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $environment->id, 'branch' => 'main', 'status' => 'queued', 'release_id' => $releases[1]->id]);

    $result = app(ReleaseRetentionService::class)->prune();

    expect($result)->toBe(['expired' => 1, 'failed' => 0])
        ->and($releases[0]->fresh()->status)->toBe('published')
        ->and($releases[1]->fresh()->status)->toBe('published')
        ->and($releases[2]->fresh()->status)->toBe('expired')
        ->and($releases[2]->fresh()->expired_at)->not->toBeNull()
        ->and($releases[3]->fresh()->status)->toBe('published')
        ->and($releases[4]->fresh()->status)->toBe('published');

    $disk->assertMissing(["releases/{$site->id}/r3.tar.gz", "releases/{$site->id}/r3.json", "releases/{$site->id}/r3.sig"]);
    $disk->assertExists("releases/{$site->id}/r1.tar.gz");
});

test('a release stops being protected once a newer one is live', function (): void {
    config()->set('lifna.releases.keep_per_site', 1);
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $old = Release::factory()->create(['site_id' => $site->id, 'published_at' => now()->subDay(), 'artifact_path' => 'releases/old.tar.gz']);
    $new = Release::factory()->create(['site_id' => $site->id, 'published_at' => now(), 'artifact_path' => 'releases/new.tar.gz']);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $environment->id, 'branch' => 'main', 'status' => 'success', 'release_id' => $old->id]);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $environment->id, 'branch' => 'main', 'status' => 'success', 'release_id' => $new->id]);

    app(ReleaseRetentionService::class)->prune();

    expect($old->fresh()->status)->toBe('expired')
        ->and($new->fresh()->status)->toBe('published');
});

test('the prune command reports without deleting in dry-run mode', function (): void {
    config()->set('lifna.releases.keep_per_site', 1);
    $site = Site::factory()->create();
    Release::factory()->count(3)->create(['site_id' => $site->id, 'artifact_path' => 'releases/x.tar.gz']);

    $this->artisan('lifna:prune-releases --dry-run')
        ->expectsOutputToContain('Would expire 2 release(s)')
        ->assertSuccessful();

    expect(Release::query()->where('status', 'published')->count())->toBe(3);
});

test('signing fails clearly when no signing key is configured', function (): void {
    config()->set('lifna.releases.signing_key');

    expect(fn (): Release => releaseTestPackage(Site::factory()->create(), $this->workspace))
        ->toThrow(ReleaseArtifactException::class, 'LIFNA_RELEASE_SIGNING_KEY is missing or invalid');

    expect(Release::query()->sole()->status)->toBe('failed')
        ->and(Storage::disk('releases')->allFiles())->toBe([]);
});

test('the signing key command prints a usable key pair', function (): void {
    $this->artisan('lifna:release-signing-key')
        ->expectsOutputToContain('LIFNA_RELEASE_SIGNING_KEY=')
        ->assertSuccessful();
});
