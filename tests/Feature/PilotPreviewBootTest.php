<?php

use App\Services\RealSiteProvisioningService;
use Illuminate\Support\Facades\File;

test('container failure messages keep the boot output and drop health-check noise', function (): void {
    $boot = "[lifna] First boot — cloning repo...\n[lifna] Running composer install...\nKilled\n";
    $noise = str_repeat("127.0.0.1 - - [09/Dec/2026:23:36:32 +0000] \"GET /lifna-healthz HTTP/1.1\" 200 309 \"-\" \"curl/8.14.1\"\n", 200);

    $summary = (new RealSiteProvisioningService)->summariseContainerLogs($boot . $noise . "[lifna] SQLite settings appended to settings.php.\n");

    expect($summary)->toContain('Running composer install')
        ->toContain('Killed')
        ->toContain('SQLite settings appended')
        ->not->toContain('lifna-healthz')
        ->and((new RealSiteProvisioningService)->summariseContainerLogs($noise))->toBe('No container logs were available.');
});

test('the runner finishes an interrupted first-boot composer install', function (): void {
    $entrypoint = File::get(base_path('docker/drupal-runner/entrypoint.sh'));

    expect($entrypoint)->toContain('if [ -f composer.json ] && [ ! -f vendor/autoload.php ]; then')
        ->and(strpos($entrypoint, 'vendor/autoload.php missing'))->toBeLessThan(strpos($entrypoint, 'COMPOSER_DOCROOT='));
});
