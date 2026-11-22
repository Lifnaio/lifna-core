<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('installer retirement preserves unrelated processes and pending installs', function (): void {
    $result = new Process(['python3', '-B', base_path('tests/python/test_retire_heal_loop.py')]);
    $result->run();
    expect($result->isSuccessful())->toBeTrue($result->getErrorOutput());
});

test('legacy periodic healer skips installed sites before invoking php', function (): void {
    $directory = storage_path('framework/testing/heal-' . Str::random(8));
    File::ensureDirectoryExists($directory);
    $script = str_replace('/var/www/html', $directory, File::get(base_path('docker/drupal-runner/lifna-heal.sh')));
    File::put($directory . '/heal.sh', $script);
    File::put($directory . '/php', "#!/bin/sh\nprintf called > " . escapeshellarg($directory . '/php-called') . "\nexit 1\n");
    chmod($directory . '/php', 0755);
    try {
        $result = new Process(['/bin/bash', $directory . '/heal.sh'], env: ['PATH' => $directory]);
        $result->run();
        expect($result->isSuccessful())->toBeTrue($result->getErrorOutput())
            ->and($result->getOutput())->toBe('')
            ->and(file_exists($directory . '/php-called'))->toBeFalse();
        File::put($directory . '/.lifna-install-pending', '');
        $result->run();
        expect(file_exists($directory . '/php-called'))->toBeTrue();
        unlink($directory . '/php-called');
        unlink($directory . '/.lifna-install-pending');
        $forced = new Process(['/bin/bash', $directory . '/heal.sh', '--force'], env: ['PATH' => $directory]);
        $forced->run();
        expect(file_exists($directory . '/php-called'))->toBeTrue();
    } finally {
        File::deleteDirectory($directory);
    }
});

test('runtime rollout updates both scripts before repair and retires the existing loop', function (bool $copyFails): void {
    $directory = storage_path('framework/testing/rollout-' . Str::random(8));
    File::ensureDirectoryExists($directory);
    $log = escapeshellarg($directory . '/calls');
    $exit = $copyFails ? 1 : 0;
    File::put($directory . '/docker', <<<SH
#!/bin/sh
printf '%s\n' "\$*" >> $log
if [ "\$1" = cp ]; then exit $exit; fi
exit 0
SH);
    chmod($directory . '/docker', 0755);
    config(['lifna.docker.binary' => $directory . '/docker']);
    $site = Site::factory()->create();
    $environment = Environment::factory()->for($site)->create();
    try {
        $result = (new RealSiteProvisioningService)->repairRuntimeConfig($environment);
        $calls = File::get($directory . '/calls');
        expect($result['success'])->toBe(! $copyFails);
        if ($copyFails) {
            expect($calls)->not->toContain('python3')->not->toContain('--force');
        } else {
            expect($calls)->toContain('lifna-heal.sh')->toContain('entrypoint.sh')->toContain('mv -f')->toContain('lifna-heal --force')->toContain('pidfd_send_signal')
                ->and(strpos($calls, 'entrypoint.sh'))->toBeLessThan(strpos($calls, 'lifna-heal --force'));
        }
    } finally {
        File::deleteDirectory($directory);
    }
})->with([false, true]);
