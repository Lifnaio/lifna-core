<?php

use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Facades\Storage;

test('completed backup archives can be mirrored to the offsite disk', function (): void {
    Storage::fake('s3');
    config()->set('lifna.backup_offsite.disk', 's3');
    config()->set('lifna.backup_offsite.prefix', 'production');

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);
    $basePath = storage_path('framework/testing/backups');
    @mkdir($basePath, 0755, true);

    $dbPath = $basePath . '/db_20260717010101.sql.gz';
    $filesPath = $basePath . '/files_20260717010101.tar.gz';
    file_put_contents($dbPath, 'db dump');
    file_put_contents($filesPath, 'files archive');

    $backup = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => $dbPath,
        'files_path' => $filesPath,
        'expires_at' => now()->addDays(30),
    ]);

    $this->artisan('lifna:sync-backups-offsite', ['--backup' => $backup->id])
        ->assertSuccessful()
        ->expectsOutputToContain('Synced 2 backup file(s); skipped 1; failed 0.');

    Storage::disk('s3')->assertExists("production/demo/main/{$backup->id}/db/db_20260717010101.sql.gz");
    Storage::disk('s3')->assertExists("production/demo/main/{$backup->id}/files/files_20260717010101.tar.gz");
    expect($backup->fresh()->offsite_status)->toBe('complete')
        ->and($backup->fresh()->offsite_paths['db'])->toContain('/db/');
});

test('offsite sync reports missing local archives as a failure', function (): void {
    Storage::fake('s3');
    config()->set('lifna.backup_offsite.disk', 's3');

    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $backup = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'manual',
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => storage_path('framework/testing/missing.sql.gz'),
    ]);

    $this->artisan('lifna:sync-backups-offsite', ['--backup' => $backup->id])
        ->assertFailed()
        ->expectsOutputToContain("Missing db archive for backup #{$backup->id}");
});

test('one failed offsite upload does not mark later backups as failed', function (): void {
    Storage::fake('s3');
    config()->set('lifna.backup_offsite.disk', 's3');
    $env = Environment::factory()->create();
    $basePath = storage_path('framework/testing/backups');
    @mkdir($basePath, 0755, true);
    $dbPath = $basePath . '/db_isolated_failure.sql.gz';
    file_put_contents($dbPath, 'db dump');

    $broken = Backup::create([
        'site_id' => $env->site_id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => storage_path('framework/testing/missing.sql.gz'),
    ]);
    $healthy = Backup::create([
        'site_id' => $env->site_id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => $dbPath,
    ]);

    $this->artisan('lifna:sync-backups-offsite')->assertFailed();

    expect($broken->fresh()->offsite_status)->toBe('failed')
        ->and($healthy->fresh()->offsite_status)->toBe('complete');

    @unlink($dbPath);
});

test('the scheduled sync skips backups that are already offsite', function (): void {
    Storage::fake('s3');
    config()->set('lifna.backup_offsite.disk', 's3');
    $env = Environment::factory()->create();
    $basePath = storage_path('framework/testing/backups');
    @mkdir($basePath, 0755, true);
    $dbPath = $basePath . '/db_already_offsite.sql.gz';
    file_put_contents($dbPath, 'db dump');

    Backup::create([
        'site_id' => $env->site_id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'complete',
        'storage_disk' => 's3',
        'offsite_status' => 'complete',
        'db_path' => $dbPath,
    ]);

    $this->artisan('lifna:sync-backups-offsite')
        ->assertSuccessful()
        ->expectsOutputToContain('Synced 0 backup file(s)');

    @unlink($dbPath);
});
