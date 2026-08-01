<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

test('mariadb database dump command failures are not hidden by gzip output', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, <<<'SH'
#!/usr/bin/env sh
while [ "$#" -gt 0 ]; do
  if [ "$1" = "sh" ] && [ "${2:-}" = "-c" ]; then
    shift 2
    exec sh -c "$1"
  fi
  shift
done
echo "unexpected fake docker invocation" >&2
exit 1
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

    $outputPath = storage_path('framework/testing/db-' . Str::random(8) . '.sql.gz');
    $result = (new RealSiteProvisioningService)->dumpDatabase($env, $outputPath);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->not->toBe('')
        ->and(is_file($outputPath) ? filesize($outputPath) : 0)->toBe(0);

    @unlink($fakeDocker);
    @unlink($outputPath);
});

test('files backup creates the Drupal files directory before archiving it', function (): void {
    $fakeDocker = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($fakeDocker));
    file_put_contents($fakeDocker, <<<'SH'
#!/usr/bin/env sh
while [ "$#" -gt 0 ]; do
  if [ "$1" = "sh" ] && [ "${2:-}" = "-lc" ]; then
    shift 2
    case "$1" in
      *"mkdir -p /var/www/html/web/sites/default/files"*"tar -czf -"*)
        tmp="$(mktemp -d)"
        mkdir -p "$tmp/files"
        tar -czf - -C "$tmp" files
        rm -rf "$tmp"
        exit 0
        ;;
    esac
  fi
  shift
done
echo "files directory was not created before archive" >&2
exit 1
SH);
    chmod($fakeDocker, 0755);

    config(['lifna.docker.binary' => $fakeDocker]);

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);
    $outputPath = storage_path('framework/testing/files-' . Str::random(8) . '.tar.gz');

    $result = (new RealSiteProvisioningService)->dumpFiles($env, $outputPath);

    expect($result['success'])->toBeTrue()
        ->and(is_file($outputPath))->toBeTrue()
        ->and(filesize($outputPath))->toBeGreaterThan(0);

    @unlink($fakeDocker);
    @unlink($outputPath);
});
