<?php

use App\Models\Environment;
use App\Models\PlatformBackup;
use App\Models\Site;
use App\Models\User;
use App\Services\ControlPlaneBackupService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

function controlPlaneAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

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

test('a missing dump tool is named and leaves no partial archive behind', function (): void {
    Notification::fake();
    $directory = storage_path('framework/testing/control-plane-missing-tool');
    config()->set('lifna.backups_path', $directory);
    config()->set('lifna.backup.control_plane_connection', 'control-plane');
    config()->set('database.connections.control-plane', [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
        'database' => 'lifna', 'username' => 'lifna', 'password' => 'test-password',
    ]);
    config()->set('lifna.backup.control_plane_dump_binary', 'no-such-dump-tool');

    $backup = app(ControlPlaneBackupService::class)->createBackup();

    expect($backup->status)->toBe('failed')
        ->and($backup->notes)->toBe('The database dump tool no-such-dump-tool is not installed on this server.')
        ->and(glob($directory . '/control-plane/*'))->toBe([]);

    File::deleteDirectory($directory);
});

test('the admin overview shows why the database backup failed', function (): void {
    PlatformBackup::create(['status' => 'failed', 'notes' => 'Example dump failure.']);

    $this->actingAs(controlPlaneAdmin())->get(route('admin.dashboard'))->assertOk()
        ->assertSee("Lifna's own database backup failed")
        ->assertSee('Example dump failure.');
});

test('the admin overview points to the hosting provider where Lifna does not back up its own database', function (): void {
    config(['lifna.docker.enabled' => false, 'lifna.backup.control_plane_dump_binary' => 'no-such-dump-tool']);
    PlatformBackup::create(['status' => 'failed', 'notes' => 'Example dump failure.']);

    $this->actingAs(controlPlaneAdmin())->get(route('admin.dashboard'))->assertOk()
        ->assertSee("relies on the hosting provider's database backups", false)
        ->assertDontSee("Lifna's own database backup failed")
        ->assertDontSee('Example dump failure.');
});

test('the admin overview shows why a site backup failed', function (): void {
    $env = Environment::factory()->for(Site::factory())->create();
    $env->site->backups()->create([
        'environment_id' => $env->id, 'type' => 'automated', 'status' => 'failed',
        'retention_tier' => 'daily', 'failure_reason' => 'Example site failure.',
    ]);

    $this->actingAs(controlPlaneAdmin())->get(route('admin.dashboard'))->assertOk()->assertSee('Example site failure.');
});
