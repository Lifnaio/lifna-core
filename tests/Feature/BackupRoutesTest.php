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

test('the backups page shows why a backup failed', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    $env = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);
    Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'manual',
        'status' => 'failed',
        'storage_disk' => 'local',
        'failure_reason' => 'The Pod could not take the backup: files archive: exit 2: disk full',
    ]);

    $this->actingAs($user)
        ->get('/sites/demo/environments/main/backups')
        ->assertOk()
        ->assertSee('The Pod could not take the backup: files archive: exit 2: disk full');
});

test('a failed backup with no recorded reason says so', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    $env = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);
    Backup::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'manual', 'status' => 'failed', 'storage_disk' => 'local']);

    $this->actingAs($user)
        ->get('/sites/demo/environments/main/backups')
        ->assertSee('No reason was recorded for this backup');
});

test('a backup job that dies marks its backup and action failed', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $backup = Backup::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'manual', 'status' => 'running', 'storage_disk' => 'local']);
    $action = Action::create(['site_id' => $site->id, 'environment_id' => $env->id, 'user_id' => $user->id, 'type' => 'backup', 'status' => 'running', 'started_at' => now()]);

    (new CreateBackupJob($site, $env, 'manual', $user->id, $backup, $action->id))->failed(new RuntimeException('timed out'));

    expect($backup->fresh()->status)->toBe('failed')
        ->and($backup->fresh()->failure_reason)->toContain('stopped before it finished')
        ->and($action->fresh()->status)->toBe('failed');
});

