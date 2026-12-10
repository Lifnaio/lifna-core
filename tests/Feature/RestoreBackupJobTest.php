<?php

declare(strict_types=1);

use App\Jobs\RestoreBackupJob;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;

function restorableBackup(Environment $source): Backup
{
    $db = sys_get_temp_dir() . '/lifna-db-' . bin2hex(random_bytes(4)) . '.sql.gz';
    file_put_contents($db, gzencode('CREATE TABLE test (id int);'));
    $directory = sys_get_temp_dir() . '/lifna-restore-src-' . bin2hex(random_bytes(4));
    mkdir($directory . '/files', 0755, true);
    file_put_contents($directory . '/files/index.txt', 'public file');
    $files = $directory . '.tar.gz';
    exec('tar -czf ' . escapeshellarg($files) . ' -C ' . escapeshellarg($directory) . ' files');

    return Backup::create([
        'site_id' => $source->site_id,
        'environment_id' => $source->id,
        'type' => 'manual',
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => $db,
        'files_path' => $files,
    ]);
}

beforeEach(function (): void {
    app()->instance(SiteProvisioningService::class, new MockSiteProvisioningService);
    config()->set('lifna.backups_path', storage_path('framework/testing/backups'));
});

test('a clean restore into a non-production environment records a restore test', function (): void {
    $site = Site::factory()->create();
    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $staging = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'dev']);
    $backup = restorableBackup($production);

    RestoreBackupJob::dispatchSync($backup, $staging, User::factory()->create()->id);

    expect($backup->fresh()->restore_tested_at)->not->toBeNull()
        ->and($backup->fresh()->verified_at)->not->toBeNull();
});

test('restoring into production does not count as a restore test', function (): void {
    $site = Site::factory()->create();
    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $backup = restorableBackup($production);

    RestoreBackupJob::dispatchSync($backup, $production, User::factory()->create()->id);

    expect($backup->fresh()->restore_tested_at)->toBeNull();
});
