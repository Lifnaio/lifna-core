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

    $site->buildCommands()->create([
        'name' => 'Compile theme',
        'command' => 'npm run build',
        'order' => 10,
        'enabled' => true,
        'environments' => ['preview'],
    ]);
    $site->buildCommands()->create([
        'name' => 'Production only',
        'command' => 'npm run prod',
        'order' => 20,
        'enabled' => true,
        'environments' => ['production'],
    ]);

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
        ->and($action->log)->toContain('Running build command: Compile theme')
        ->and($action->log)->toContain('built npm run build');
});

test('code sync fails when a build command fails', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $main = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'slug' => 'main']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-test']);

    $site->buildCommands()->create([
        'name' => 'Compile theme',
        'command' => 'npm run build',
        'enabled' => true,
        'environments' => ['preview'],
    ]);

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

    expect($preview->fresh()->health_message)->toBe('build command failed: Compile theme')
        ->and($action->status)->toBe('failed')
        ->and($action->log)->toContain('asset build failed')
        ->and($action->log)->toContain('FAILED: build command failed: Compile theme');
});
