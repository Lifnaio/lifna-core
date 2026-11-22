<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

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
        ->and($captured)->toContain('chmod u+w /var/www/html/web/sites/default')
        ->and($captured)->toContain('-name settings.php')
        ->and($captured)->toContain('git reset --hard origin/main')
        ->and($captured)->toContain('tee /var/www/html/web/sites/default/lifna.settings.php')
        ->and($captured)->toContain('include __DIR__ . "/lifna.settings.php"');

    @unlink($fakeDocker);
    @unlink($capturePath);
});
