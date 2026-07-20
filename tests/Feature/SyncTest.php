<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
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
