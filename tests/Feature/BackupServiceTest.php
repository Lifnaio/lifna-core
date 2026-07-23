<?php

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
