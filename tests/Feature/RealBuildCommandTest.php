<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('real build commands use writable npm cache environment', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n' "\$@" > {$escapedCapturePath}
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->runBuildCommand($env, 'npm install && npm run css');

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($capturePath))->toContain('HOME=/tmp')
        ->and(file_get_contents($capturePath))->toContain('NPM_CONFIG_CACHE=/tmp/.npm')
        ->and(file_get_contents($capturePath))->toContain('npm install && npm run css');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('production composer installs exclude development dependencies', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n' "$@" > {$escapedCapturePath}
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->runComposerInstall($env);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($capturePath))->toContain('rm -rf vendor')
        ->and(file_get_contents($capturePath))->toContain('composer install --no-dev');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('branch code sync uses the production composer install command', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
cat >/dev/null
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $source = Environment::factory()->for($site)->create(['slug' => 'main']);
    $target = Environment::factory()->for($site)->create(['slug' => 'preview']);

    $result = (new RealSiteProvisioningService)->syncCodebase($source, $target);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($capturePath))->toContain('composer install --no-dev')
        ->and(file_get_contents($capturePath))->toContain('rm -rf vendor');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real runtime repair checks for the managed settings include statement', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->repairRuntimeConfig($env);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($capturePath))->toContain('mktemp')
        ->and(file_get_contents($capturePath))->toContain('awk')
        ->and(file_get_contents($capturePath))->toContain('include __DIR__ . "/lifna.settings.php"');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real runtime preparation restores managed settings before healing', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->prepareRuntimeConfig($env);
    $captured = file_get_contents($capturePath);

    expect($result['success'])->toBeTrue()
        ->and($captured)->toContain('tee /var/www/html/web/sites/default/lifna.settings.php')
        ->and($captured)->toContain('include __DIR__ . "/lifna.settings.php"')
        ->and($captured)->toContain('/var/www/html/web/sites/default/files/php')
        ->and($captured)->toContain('/usr/local/bin/lifna-heal');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real runtime preparation uses composer declared public html docroot', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
if printf '%s' "\$*" | grep -q "drupal-scaffold"; then
  printf '%s' '/var/www/html/public_html'
fi
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create([
        'slug' => 'emilylevy',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->prepareRuntimeConfig($env);
    $captured = file_get_contents($capturePath);

    expect($result['success'])->toBeTrue()
        ->and($captured)->toContain('tee /var/www/html/public_html/sites/default/lifna.settings.php')
        ->and($captured)->toContain('settings_file="${sites_default}/settings.php"')
        ->and($captured)->toContain('/var/www/html/public_html/sites/default/files/php')
        ->and($env->fresh()->drupal_docroot)->toBe('/var/www/html/public_html')
        ->and($captured)->toContain('/usr/local/bin/lifna-heal');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real runtime preparation clears install marker when imported mariadb install is complete', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
if printf '%s' "\$*" | grep -q "users_field_data"; then
  printf '1'
fi
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create([
        'slug' => 'emilylevy',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->prepareRuntimeConfig($env);
    $captured = file_get_contents($capturePath);

    expect($result['success'])->toBeTrue()
        ->and($captured)->toContain('information_schema.tables')
        ->and($captured)->toContain('users_field_data')
        ->and($captured)->toContain('rm -f /var/www/html/.lifna-install-pending')
        ->and($captured)->toContain('/usr/local/bin/lifna-heal');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real files restore accepts public html files archives', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    $archivePath = storage_path('framework/testing/files-upload-' . Str::random(8) . '.tar.gz');
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
if printf '%s' "\$*" | grep -q "drupal-scaffold"; then
  printf '%s' '/var/www/html/public_html'
fi
exit 0
SH);
    chmod($fakeDocker, 0755);
    file_put_contents($archivePath, 'not inspected by fake docker');

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create([
        'slug' => 'emilylevy',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->restoreFiles($env, $archivePath);
    $captured = file_get_contents($capturePath);

    expect($result['success'])->toBeTrue()
        ->and($captured)->toContain("docroot='/var/www/html/public_html'")
        ->and($captured)->toContain('${tmp}/public_html/sites/default/files')
        ->and($captured)->toContain('mv "${source_dir}" "${sites_default}/files"')
        ->and($captured)->toContain('tee /var/www/html/public_html/sites/default/lifna.settings.php');

    $restoreCommand = (string) collect(explode("\n---\n", $captured))
        ->first(fn (string $command): bool => str_contains($command, 'tar -xzf -'));
    $script = substr($restoreCommand, strpos($restoreCommand, "set -e\n"));
    $fixtureRoot = storage_path('framework/testing/files-restore-' . Str::random(8));

    try {
        foreach ([
            'files',
            'web/sites/default/files',
            'public_html/sites/default/files',
            'sites/default/files',
            'var/www/html/web/sites/default/files',
            'var/www/html/public_html/sites/default/files',
            'var/www/html/sites/default/files',
        ] as $archiveDirectory) {
            File::deleteDirectory($fixtureRoot);
            File::ensureDirectoryExists($fixtureRoot . '/source/' . $archiveDirectory);
            file_put_contents($fixtureRoot . '/source/' . $archiveDirectory . '/media.txt', 'uploaded media');
            File::ensureDirectoryExists($fixtureRoot . '/target/sites/default/files');
            file_put_contents($fixtureRoot . '/target/sites/default/files/old.txt', 'old media');

            (new Process(['tar', '-czf', $archivePath, '-C', $fixtureRoot . '/source', $archiveDirectory]))->mustRun();
            $restore = new Process(['sh', '-c', str_replace(
                "docroot='/var/www/html/public_html'",
                'docroot=' . escapeshellarg($fixtureRoot . '/target'),
                $script,
            )]);
            $restore->setInput(file_get_contents($archivePath));
            $restore->mustRun();

            expect(file_get_contents($fixtureRoot . '/target/sites/default/files/media.txt'))->toBe('uploaded media')
                ->and(file_exists($fixtureRoot . '/target/sites/default/files/old.txt'))->toBeFalse();
        }
    } finally {
        File::deleteDirectory($fixtureRoot);
    }

    @unlink($fakeDocker);
    @unlink($capturePath);
    @unlink($archivePath);
});

test('real runtime preparation clears install marker after successful DDEV database push', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create([
        'slug' => 'emilylevy',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);
    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $site->user_id,
        'type' => 'sync',
        'status' => 'success',
        'progress' => 100,
        'message' => 'Database restored from DDEV.',
        'started_at' => now(),
        'finished_at' => now(),
        'metadata' => [
            'source' => 'ddev_api',
            'ddev_action' => 'push_database',
        ],
    ]);

    $result = (new RealSiteProvisioningService)->prepareRuntimeConfig($env);
    $captured = file_get_contents($capturePath);

    expect($result['success'])->toBeTrue()
        ->and($captured)->toContain('users_field_data')
        ->and($captured)->toContain('rm -f /var/www/html/.lifna-install-pending')
        ->and($captured)->toContain('/usr/local/bin/lifna-heal');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real runtime preparation uses a public html Drupal document root', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
if printf '%s' "\$*" | grep -q 'drupal-scaffold'; then
  printf '%s' '/var/www/html/public_html'
fi
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo', 'db_driver' => 'mariadb']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->prepareRuntimeConfig($env);
    $captured = file_get_contents($capturePath);

    expect($result['success'])->toBeTrue()
        ->and($captured)->toContain('tee /var/www/html/public_html/sites/default/lifna.settings.php')
        ->and($captured)->toContain('drupal-scaffold')
        ->and($captured)->toContain('/var/www/html/public_html/sites/default')
        ->and($captured)->toContain('/var/www/html/public_html/sites/default/files/php')
        ->and($env->fresh()->drupal_docroot)->toBe('/var/www/html/public_html');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real git hard reset restores managed settings immediately', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'db_driver' => 'mariadb',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->runGitCommand($env, ['reset', '--hard', 'origin/main']);
    $captured = file_get_contents($capturePath);

    expect($result['success'])->toBeTrue()
        ->and($captured)->toContain('for sites_default in /var/www/html/web/sites/default')
        ->and($captured)->toContain('chmod u+w "$sites_default"')
        ->and($captured)->toContain('-name settings.php')
        ->and($captured)->toContain('git reset --hard origin/main')
        ->and($captured)->toContain('tee /var/www/html/web/sites/default/lifna.settings.php')
        ->and($captured)->toContain('include __DIR__ . "/lifna.settings.php"');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('real git composer lock reads ignore stderr noise on success', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, <<<'SH'
#!/usr/bin/env sh
case "$*" in
  *" git show origin/main:composer.lock"*)
    printf '%s\n' '{"packages":[{"name":"drupal/core","version":"10.4.0","require":{"php":"^8.3"}}],"plugin-api-version":"2.6.0","metadata":{"token":"fixture-token"}}'
    printf '%s\n' 'warning: harmless git stderr noise' >&2
    exit 0
    ;;
esac
exit 0
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->runGitCommand($env, ['show', 'origin/main:composer.lock']);

    expect($result['success'])->toBeTrue()
        ->and(json_decode((string) $result['output'], true, flags: JSON_THROW_ON_ERROR))->toHaveKey('packages')
        ->and($result['output'])->toContain('"token":"fixture-token"')
        ->and($result['output'])->not->toContain('stderr noise');

    @unlink($fakeDocker);
});

test('real SQLite resolver uses the live Drupal database path', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, <<<'SH'
#!/usr/bin/env sh
case "$*" in
  *" vendor/bin/drush php:eval "*)
    printf '%s\n' '/var/www/html/web/sites/default/files/.ht.sqlite'
    exit 0
    ;;
  *" test -f /var/www/html/web/sites/default/files/.ht.sqlite"*)
    exit 0
    ;;
esac
exit 1
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->resolveSqliteDatabasePath($env);

    expect($result)->toMatchArray([
        'success' => true,
        'path' => '/var/www/html/web/sites/default/files/.ht.sqlite',
        'exit_code' => 0,
    ]);

    @unlink($fakeDocker);
});

test('real SQLite resolver scans a legacy site when Drush is unavailable', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, <<<'SH'
#!/usr/bin/env sh
case "$*" in
  *" vendor/bin/drush php:eval "*)
    printf '%s\n' 'vendor/bin/drush is unavailable' >&2
    exit 127
    ;;
  *" test -f "*)
    exit 1
    ;;
  *"find /var/www/html -xdev"*)
    printf '%s\n' '/var/www/html/sites/default/files/eden.db'
    exit 0
    ;;
esac
exit 1
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->resolveSqliteDatabasePath($env);

    expect($result)->toMatchArray([
        'success' => true,
        'path' => '/var/www/html/sites/default/files/eden.db',
        'exit_code' => 0,
    ]);

    @unlink($fakeDocker);
});

test('real SQLite resolver rejects ambiguous legacy database paths', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, <<<'SH'
#!/usr/bin/env sh
case "$*" in
  *" vendor/bin/drush php:eval "*)
    exit 127
    ;;
  *" test -f "*)
    exit 1
    ;;
  *"find /var/www/html -xdev"*)
    printf '%s\n' '/var/www/html/sites/default/files/eden.db'
    printf '%s\n' '/var/www/html/backups/eden.sqlite'
    exit 0
    ;;
esac
exit 1
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->resolveSqliteDatabasePath($env);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('Multiple SQLite database files were found')
        ->and($result['output'])->toContain('/var/www/html/backups/eden.sqlite');

    @unlink($fakeDocker);
});

test('composer audit keeps the JSON report intact when advisories are found', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $report = json_encode(['advisories' => ['drupal/core' => [[
        'advisoryId' => 'SA-CORE-2026-001',
        'title' => 'Drupal core - Access bypass via password reset token',
    ]]]]);
    file_put_contents($fakeDocker, "#!/usr/bin/env sh\nprintf '%s' " . escapeshellarg($report) . "\necho 'Warning: The lock file is not up to date' >&2\nexit 1\n");
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->runComposerAudit($env);

    expect($result['success'])->toBeTrue()
        ->and($result['exit_code'])->toBe(1)
        ->and($result['output'])->toBe($report)
        ->and($result['error_output'])->toContain('lock file is not up to date');

    @unlink($fakeDocker);
});

test('composer audit reports a crash as unsuccessful', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, "#!/usr/bin/env sh\necho 'Error: No such container' >&2\nexit 125\n");
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->runComposerAudit($env);

    expect($result['success'])->toBeFalse()
        ->and($result['error_output'])->toContain('No such container');

    @unlink($fakeDocker);
});

test('targeted composer updates are not blocked by advisories on other locked packages', function (): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, "#!/usr/bin/env sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($capturePath) . "\nexit 0\n");
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->runComposerUpdate($env, ['twig/twig']);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($capturePath))->toContain('COMPOSER_NO_SECURITY_BLOCKING=1')
        ->and(file_get_contents($capturePath))->toContain('--with-all-dependencies');

    @unlink($fakeDocker);
    @unlink($capturePath);
});

test('browser install stays pending while drush bootstraps a half-finished install', function (string $uid1, bool $pending): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    // Drush bootstraps fine; the sidecar query reports whether uid 1 is still the installer placeholder.
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
case "\$*" in
  *"--field=bootstrap"*) echo Successful ;;
  *information_schema*) printf '{$uid1}' ;;
esac
exit 0
SH);
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'half', 'db_driver' => 'mariadb']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'lifna-half-main-1-data',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->browserInstallPending($env);
    $captured = file_get_contents($capturePath);

    expect($result)->toBe($pending)
        ->and(str_contains($captured, 'rm -f /var/www/html/.lifna-install-pending'))->toBe(! $pending);

    @unlink($fakeDocker);
    @unlink($capturePath);
})->with([
    'installer mid-batch' => ['0', true],
    'admin account configured' => ['1', false],
]);

test('restarting the browser installer recreates the database only while the install is pending', function (string $uid1, bool $reset): void {
    $capturePath = storage_path('framework/testing/docker-args-' . Str::random(8) . '.txt');
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    $escapedCapturePath = escapeshellarg($capturePath);
    file_put_contents($fakeDocker, <<<SH
#!/usr/bin/env sh
printf '%s\n---\n' "\$*" >> {$escapedCapturePath}
case "\$*" in
  *"--field=bootstrap"*) echo Successful ;;
  *information_schema*) printf '{$uid1}' ;;
  *"exec -i lifna-redo-db mariadb"*) cat >> {$escapedCapturePath} ;;
esac
exit 0
SH);
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'redo', 'db_driver' => 'mariadb', 'db_root_password' => 'rootpw']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'lifna-redo-main-1-data',
        'db_name' => 'drupal_main',
        'db_user' => 'drupal_main',
        'db_password' => 'secret',
    ]);

    $result = (new RealSiteProvisioningService)->restartBrowserInstall($env);
    $captured = (string) file_get_contents($capturePath);

    expect($result['success'])->toBe($reset)
        ->and(str_contains($captured, 'DROP DATABASE IF EXISTS `drupal_main`; CREATE DATABASE `drupal_main`'))->toBe($reset)
        ->and(str_contains($captured, "GRANT ALL ON `drupal_main`.* TO 'drupal_main'@'%'"))->toBe($reset);

    @unlink($fakeDocker);
    @unlink($capturePath);
})->with([
    'installer stuck mid-batch' => ['0', true],
    'site already installed' => ['1', false],
]);
