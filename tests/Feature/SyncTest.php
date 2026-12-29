<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\SyncService;

test('sync requires confirmation when source is production', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $dev = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'develop']);

    $result = app(SyncService::class)->sync($site, $main, $dev, $user, confirmed: false);

    expect($result['status'])->toBe('requires_confirmation')
        ->and($result['message'])->toContain('personal data');
});

test('confirmed sync queues a job and flips target to syncing', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $dev = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'develop']);

    $result = app(SyncService::class)->sync($site, $main, $dev, $user, confirmed: true, mode: 'data');

    expect($result['status'])->toBe('queued');
    expect($dev->fresh()->status)->toBe('syncing');
    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\SyncEnvironmentJob::class);
});

test('invalid mode falls back to full', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $dev = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'develop']);

    $result = app(SyncService::class)->sync($site, $main, $dev, $user, confirmed: true, mode: 'nonsense');

    expect($result['message'])->toContain('full');
});

test('code sync runs matching build commands for new branch environments', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-test']);

    $site->update(['build_steps' => ['preview' => 'npm run build', 'production' => 'npm run prod']]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $commands = [];

        public function runBuildCommand(Environment $env, string $command): array
        {
            $this->commands[] = $command;

            return [
                'success' => true,
                'output' => "built {$command}\n",
                'exit_code' => 0,
            ];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    app(SyncService::class)->runSync($main, $preview, $user, 'code');

    $action = $site->actions()->where('type', 'sync')->latest('id')->first();

    expect($provisioner->commands)->toBe(['npm run build'])
        ->and($action->status)->toBe('success')
        ->and($action->log)->toContain('Running site-wide build step: npm run build')
        ->and($action->log)->toContain('built npm run build');
});

test('code sync fails when a build command fails', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-test']);

    $site->update(['build_steps' => ['preview' => 'npm run build']]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runBuildCommand(Environment $env, string $command): array
        {
            return [
                'success' => false,
                'output' => 'asset build failed',
                'exit_code' => 1,
            ];
        }
    });

    app(SyncService::class)->runSync($main, $preview, $user, 'code');

    $action = $site->actions()->where('type', 'sync')->latest('id')->first();

    expect($preview->fresh()->health_message)->toBe('site-wide build step failed: npm run build')
        ->and($action->status)->toBe('failed')
        ->and($action->log)->toContain('asset build failed')
        ->and($action->log)->toContain('FAILED: site-wide build step failed: npm run build');
});

test('code sync gives a clear composer failure summary and retains the full log', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'php_version' => '8.4']);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'preview',
        'slug' => 'feature-test',
        'php_version' => '8.4',
    ]);
    $composerOutput = 'Your requirements could not be resolved to an installable set of packages. Your PHP version (8.4.0) does not satisfy drupal/example.';

    app()->instance(SiteProvisioningService::class, new class($composerOutput) extends MockSiteProvisioningService
    {
        public function __construct(private readonly string $composerOutput) {}

        public function syncCodebase(Environment $source, Environment $target): array
        {
            return ['success' => false, 'output' => $this->composerOutput, 'exit_code' => 2];
        }
    });

    app(SyncService::class)->runSync($main, $preview, $user, 'code');

    $action = $site->actions()->where('type', 'sync')->latest('id')->firstOrFail();

    expect($preview->fresh()->health_message)
        ->toBe('This branch’s dependencies are not compatible with PHP 8.4. Open the technical log for the Composer output and exit code.')
        ->and($preview->fresh()->health_message)->not->toContain($composerOutput)
        ->and($action->status)->toBe('failed')
        ->and($action->log)->toContain('--- Composer dependency sync ---')
        ->and($action->log)->toContain($composerOutput);
});

test('a sync step the host cannot run fails the action instead of leaving it running', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-test', 'status' => 'syncing']);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function syncCodebase(Environment $source, Environment $target): array
        {
            throw new App\Exceptions\ServerExecutionUnavailableException('Codebase sync is not available here.');
        }
    });

    (new App\Jobs\SyncEnvironmentJob($main, $preview, $user->id, 'code'))->handle(app(SyncService::class));

    $action = $site->actions()->where('type', 'sync')->latest('id')->firstOrFail();
    expect($action->status)->toBe('failed')
        ->and($action->message)->toBe('Sync failed: Codebase sync is not available here.')
        ->and($preview->fresh()->status)->toBe('active');
});

test('a sync job that times out fails its running action', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-test', 'status' => 'syncing']);
    $action = app(App\Services\ActionRecorder::class)->start('sync', $site, $preview, $user, 'Sync (code) from main');

    (new App\Jobs\SyncEnvironmentJob($main, $preview, $user->id, 'code'))->failed(new RuntimeException('Job timed out.'));

    expect($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->message)->toBe('Sync stopped: Job timed out.')
        ->and($preview->fresh()->status)->toBe('active');
});

test('a failed source snapshot says why', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-test']);
    app()->instance(App\Services\BackupService::class, Mockery::mock(App\Services\BackupService::class, function ($mock) use ($site, $main): void {
        $mock->shouldReceive('createPreSyncBackup');
        $mock->shouldReceive('createManualBackup')->andReturn($site->backups()->create([
            'environment_id' => $main->id, 'type' => 'manual', 'status' => 'failed', 'storage_disk' => 'local',
            'notes' => 'Backups on Pods need LIFNA_BACKUPS_ENABLED=true.',
        ]));
    }));

    app(SyncService::class)->runSync($main, $preview, $user, 'data');

    expect($site->actions()->where('type', 'sync')->latest('id')->value('message'))
        ->toBe('Sync failed: source snapshot did not complete (failed): Backups on Pods need LIFNA_BACKUPS_ENABLED=true.');
});

test('a data sync onto a pod restores the source snapshot through the pod and then scrubs it', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $pod = App\Models\Server::factory()->create();
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main', 'server_id' => $pod->id, 'server_path' => null]);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-test', 'server_id' => $pod->id, 'server_path' => null]);
    $snapshot = $site->backups()->create([
        'environment_id' => $main->id, 'type' => 'manual', 'status' => 'complete', 'storage_disk' => 's3',
        'offsite_paths' => ['db' => 'db.enc', 'files' => 'files.enc'], 'archive_checksums' => ['db' => str_repeat('a', 64), 'files' => str_repeat('b', 64)],
    ]);
    app()->instance(App\Services\BackupService::class, Mockery::mock(App\Services\BackupService::class, function ($mock) use ($snapshot): void {
        $mock->shouldReceive('createPreSyncBackup');
        $mock->shouldReceive('createManualBackup')->andReturn($snapshot);
    }));
    app()->instance(App\Services\PodBackupService::class, Mockery::mock(App\Services\PodBackupService::class, function ($mock) use ($snapshot, $preview): void {
        $mock->shouldReceive('handles')->andReturnTrue();
        $mock->shouldReceive('restore')->once()->withArgs(fn ($backup, $target, $sanitisedAfter): bool => $backup->is($snapshot) && $target->is($preview) && $sanitisedAfter === true);
    }));
    app()->instance(App\Services\DatabaseSanitizerService::class, Mockery::mock(App\Services\DatabaseSanitizerService::class, function ($mock): void {
        $mock->shouldReceive('sanitize')->once()->andReturn(['success' => true, 'output' => 'Scrubbed.']);
    }));

    app(SyncService::class)->runSync($main, $preview, $user, 'data');

    expect($site->actions()->where('type', 'sync')->latest('id')->value('status'))->toBe('success');
});

test('nothing is copied into Production when the backup before it fails', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main', 'status' => 'syncing']);
    $dev = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'develop']);
    app()->instance(App\Services\BackupService::class, Mockery::mock(App\Services\BackupService::class, function ($mock) use ($site, $main): void {
        $mock->shouldReceive('createPreSyncBackup')->once()->andReturn($site->backups()->create([
            'environment_id' => $main->id, 'type' => 'pre_sync', 'status' => 'failed', 'storage_disk' => 'local', 'notes' => 'The disk is full.',
        ]));
        $mock->shouldNotReceive('createManualBackup');
        $mock->shouldNotReceive('restore');
    }));

    app(SyncService::class)->runSync($dev, $main, $user, 'data');

    $action = $site->actions()->where('type', 'sync')->latest('id')->firstOrFail();
    expect($action->status)->toBe('failed')
        ->and($action->message)->toStartWith('The backup taken before the copy failed, so nothing was changed')
        ->and($main->fresh()->status)->toBe('active');
});
