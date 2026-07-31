<?php

use App\Jobs\CreateBackupJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

test('env-scoped backups index is accessible to the site owner', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $this->actingAs($user)
        ->get('/sites/demo/environments/main/backups')
        ->assertOk()
        ->assertSee('Backups');
});

test('site-level /backups route no longer exists', function (): void {
    $user = User::factory()->create();
    Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);

    $this->actingAs($user)
        ->get('/sites/demo/backups')
        ->assertNotFound();
});

test('manual backup request creates a pending backup and queues the worker job', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    $env = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $this->actingAs($user)
        ->post('/sites/demo/environments/main/backups')
        ->assertRedirect()
        ->assertSessionHas('success');

    $backup = Backup::query()->where('site_id', $site->id)->first();

    expect($backup)->not->toBeNull()
        ->and($backup->environment_id)->toBe($env->id)
        ->and($backup->created_by)->toBe($user->id)
        ->and($backup->type)->toBe('manual')
        ->and($backup->status)->toBe('pending');

    $action = Action::query()->where('type', 'backup')->first();

    expect($action)->not->toBeNull()
        ->and($action->site_id)->toBe($site->id)
        ->and($action->environment_id)->toBe($env->id)
        ->and($action->user_id)->toBe($user->id)
        ->and($action->status)->toBe('pending')
        ->and($action->metadata)->toBe(['backup_id' => $backup->id]);

    Queue::assertPushedOn('backups', CreateBackupJob::class);
});
