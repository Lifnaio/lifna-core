<?php

use App\Jobs\CreateBackupJob;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Notifications\BackupFailedNotification;
use App\Services\BackupService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Notification;

test('manual backup failures notify the site owner and store the error', function (): void {
    Notification::fake();

    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function dumpDatabase(Environment $env, string $outputPath): array
        {
            return [
                'success' => false,
                'output' => 'mysqldump could not connect',
                'exit_code' => 1,
            ];
        }
    });

    $backup = app(BackupService::class)->createManualBackup($site, $env, $user);

    expect($backup->status)->toBe('failed');
    expect($backup->notes)->toContain('mysqldump could not connect');
    Notification::assertSentTo($user, BackupFailedNotification::class);
});

test('pre deploy backup failures are recorded without sending standalone email', function (): void {
    Notification::fake();

    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function dumpDatabase(Environment $env, string $outputPath): array
        {
            return [
                'success' => false,
                'output' => 'database is not installed yet',
                'exit_code' => 1,
            ];
        }
    });

    $backup = app(BackupService::class)->createPreDeployBackup($site, $env);

    expect($backup->status)->toBe('failed');
    expect($backup->notes)->toContain('database is not installed yet');
    Notification::assertNotSentTo($user, BackupFailedNotification::class);
});

test('queued manual backup job completes an existing pending backup', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $basePath = storage_path('framework/testing/backups');

    config()->set('lifna.backups_path', $basePath);
    app()->instance(SiteProvisioningService::class, new MockSiteProvisioningService);

    $backup = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'created_by' => $user->id,
        'type' => 'manual',
        'status' => 'pending',
        'storage_disk' => 'local',
        'expires_at' => now()->addDays(30),
    ]);

    (new CreateBackupJob($site, $env, 'manual', $user->id, $backup))
        ->handle(app(BackupService::class));

    $backup->refresh();

    expect($backup->status)->toBe('complete')
        ->and($backup->db_path)->not->toBeNull()
        ->and($backup->files_path)->not->toBeNull()
        ->and($site->fresh()->last_backup_at)->not->toBeNull();
});

test('new backups receive a GFS retention expiry', function (): void {
    Carbon::setTestNow('2026-11-25 02:00:00');
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    config()->set('lifna.backup.retention.daily', 7);
    app()->instance(SiteProvisioningService::class, new MockSiteProvisioningService);

    $backup = app(BackupService::class)->createManualBackup($site, $env, $user);

    expect($backup->expires_at?->toDateString())->toBe(now()->addDays(7)->toDateString());

    Carbon::setTestNow();
});

test('backup cleanup is disabled until pruning is explicitly enabled after a restore test', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $basePath = storage_path('framework/testing/backups');
    @mkdir($basePath, 0755, true);
    $dbPath = $basePath . '/old.sql.gz';
    file_put_contents($dbPath, 'old dump');

    config()->set('lifna.backup_retention_days', 5);

    $oldComplete = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => $dbPath,
        'expires_at' => now()->addDays(25),
    ]);
    $oldComplete->timestamps = false;
    $oldComplete->forceFill([
        'created_at' => now()->subDays(6),
        'updated_at' => now()->subDays(6),
    ])->save();

    $oldFailed = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'failed',
        'storage_disk' => 'local',
        'expires_at' => now()->addDays(25),
    ]);
    $oldFailed->timestamps = false;
    $oldFailed->forceFill([
        'created_at' => now()->subDays(6),
        'updated_at' => now()->subDays(6),
    ])->save();

    $recentFailed = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'failed',
        'storage_disk' => 'local',
    ]);
    $recentFailed->timestamps = false;
    $recentFailed->forceFill([
        'created_at' => now()->subDays(4),
        'updated_at' => now()->subDays(4),
    ])->save();

    $deleted = app(BackupService::class)->deleteExpiredBackups();

    expect($deleted)->toBe(0)
        ->and(file_exists($dbPath))->toBeTrue()
        ->and(Backup::find($oldComplete->id))->not->toBeNull()
        ->and(Backup::find($oldFailed->id))->not->toBeNull()
        ->and(Backup::find($recentFailed->id))->not->toBeNull();
});

test('automated production backups stay disabled until recovery review enables them', function (): void {
    config()->set('lifna.backup.enabled', false);

    $this->artisan('lifna:backup-sites')
        ->assertSuccessful()
        ->expectsOutputToContain('disabled pending recovery-plan review');
});
