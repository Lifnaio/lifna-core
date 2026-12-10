<?php

use App\Models\PlatformBackup;
use App\Services\ControlPlaneBackupService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('control-plane backup encrypts, verifies and uploads a logical MariaDB dump', function (): void {
    Storage::fake('s3');
    config()->set('lifna.backup.encryption_key', base64_encode(random_bytes(32)));
    config()->set('lifna.backup_offsite.disk', 's3');
    config()->set('lifna.backup_offsite.prefix', 'production');
    config()->set('lifna.backups_path', storage_path('framework/testing/control-plane-backups'));
    config()->set('lifna.backup.control_plane_connection', 'control-plane');
    config()->set('database.connections.control-plane', [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
        'database' => 'lifna', 'username' => 'lifna', 'password' => 'test-password',
    ]);

    $dump = storage_path('framework/testing/fake-mariadb-dump-' . Str::random(8));
    file_put_contents($dump, <<<'SH'
#!/usr/bin/env sh
printf '%s\n' 'CREATE DATABASE `db`;'
printf '%s\n' 'USE `db`;'
printf '%s\n' 'CREATE TABLE `users` (`id` bigint);'
SH);
    chmod($dump, 0755);
    config()->set('lifna.backup.control_plane_dump_binary', $dump);

    $backup = app(ControlPlaneBackupService::class)->createBackup();

    expect($backup)->toBeInstanceOf(PlatformBackup::class)
        ->and($backup->status)->toBe('complete')
        ->and($backup->verified_at)->not->toBeNull()
        ->and($backup->offsite_path)->toContain('control-plane/')
        ->and(Storage::disk('s3')->exists($backup->offsite_path))->toBeTrue()
        ->and(file_exists($backup->local_path))->toBeTrue();

    @unlink($dump);
    @unlink($backup->local_path);
});
