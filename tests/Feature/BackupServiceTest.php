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

test('new backups expire after the configured five day retention window', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    config()->set('lifna.backup_retention_days', 5);
    app()->instance(SiteProvisioningService::class, new MockSiteProvisioningService);

    $backup = app(BackupService::class)->createManualBackup($site, $env, $user);

    expect($backup->expires_at?->toDateString())->toBe(now()->addDays(5)->toDateString());
});

test('backup cleanup keeps only the configured retention window', function (): void {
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

    expect($deleted)->toBe(2)
        ->and(file_exists($dbPath))->toBeFalse()
        ->and(Backup::find($oldComplete->id))->toBeNull()
        ->and(Backup::find($oldFailed->id))->toBeNull()
        ->and(Backup::find($recentFailed->id))->not->toBeNull();
});

test('backup cleanup removes archives of backups marked deleted by site deletion', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $basePath = storage_path('framework/testing/backups-marked');
    config()->set('lifna.backups_path', $basePath);
    @mkdir($basePath, 0755, true);
    $dbPath = $basePath . '/db_20261201000000.sql.gz';
    file_put_contents($dbPath, 'dump');

    $backup = Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'automated',
        'status' => 'deleted',
        'storage_disk' => 'local',
        'db_path' => $dbPath,
        'expires_at' => now(),
    ]);

    $deleted = app(BackupService::class)->deleteExpiredBackups();

    expect($deleted)->toBe(1)
        ->and(file_exists($dbPath))->toBeFalse()
        ->and(Backup::withTrashed()->find($backup->id)->deleted_at_storage)->not->toBeNull();
});

test('backup cleanup removes old archives no backup row points at', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $basePath = storage_path('framework/testing/backups-orphans');
    config()->set('lifna.backups_path', $basePath);
    config()->set('lifna.backup_retention_days', 5);
    @mkdir($basePath . '/gone-site/live', 0755, true);
    @mkdir($basePath . '/kept-site/live', 0755, true);

    $orphan = $basePath . '/gone-site/live/files_20261101000000.tar.gz';
    $recentOrphan = $basePath . '/gone-site/live/db_20261209000000.sql.gz';
    $referenced = $basePath . '/kept-site/live/db_20261101000000.sql.gz';
    $unrelated = $basePath . '/gone-site/live/notes.txt';
    foreach ([$orphan, $recentOrphan, $referenced, $unrelated] as $path) {
        file_put_contents($path, 'x');
    }
    touch($orphan, now()->subDays(10)->getTimestamp());
    touch($referenced, now()->subDays(10)->getTimestamp());
    touch($unrelated, now()->subDays(10)->getTimestamp());

    Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'manual',
        'status' => 'complete',
        'storage_disk' => 'local',
        'db_path' => $referenced,
        'expires_at' => now()->addDays(3),
    ]);

    app(BackupService::class)->deleteExpiredBackups();

    expect(file_exists($orphan))->toBeFalse()
        ->and(file_exists($recentOrphan))->toBeTrue()
        ->and(file_exists($referenced))->toBeTrue()
        ->and(file_exists($unrelated))->toBeTrue();
});

test('failed backups remove the partial archives they wrote', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $basePath = storage_path('framework/testing/backups-partial');
    config()->set('lifna.backups_path', $basePath);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function dumpDatabase(Environment $env, string $outputPath): array
        {
            file_put_contents($outputPath, 'dump');

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }

        public function dumpFiles(Environment $env, string $outputPath): array
        {
            file_put_contents($outputPath, 'partial');

            return ['success' => false, 'output' => 'No space left on device', 'exit_code' => 1];
        }
    });

    $backup = app(BackupService::class)->createPreDeployBackup($site, $env);

    expect($backup->status)->toBe('failed')
        ->and(glob($basePath . '/' . $site->slug . '/' . $env->slug . '/*.gz'))->toBe([]);
});
