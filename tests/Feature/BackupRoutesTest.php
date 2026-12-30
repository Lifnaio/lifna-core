<?php

use App\Jobs\CreateBackupJob;
use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

test('the old per-environment backups address opens the site backups with that environment picked', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $this->actingAs($user)
        ->get('/sites/demo/environments/main/backups')
        ->assertRedirect('/sites/demo/backups?env=main');
});

test('site-level /backups is the backups section and opens on production', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'develop', 'name' => 'develop', 'type' => 'development']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main', 'name' => 'main', 'type' => 'production']);

    $this->actingAs($user)
        ->get('/sites/demo/backups')
        ->assertOk()
        ->assertSee('data-environment-picker', false)
        ->assertSee('Live site')
        ->assertSee('Next scheduled backup');
});

test('the backups section switches environment from the address', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main', 'name' => 'main', 'type' => 'production']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'develop', 'name' => 'develop', 'type' => 'development']);

    $this->actingAs($user)
        ->get('/sites/demo/backups?env=develop')
        ->assertOk()
        ->assertSee('data-scope="development"', false)
        ->assertDontSee('Live site')
        ->assertSee(route('deployments.index', ['demo', 'env' => 'develop']), false);
});

test('the backups section shows the configured retention policy', function (): void {
    config(['lifna.backup.retention' => ['daily' => 11, 'weekly' => 6, 'monthly' => 9]]);

    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main', 'type' => 'production']);

    $this->actingAs($user)
        ->get('/sites/demo/backups')
        ->assertOk()
        ->assertSee('data-retention-policy', false)
        ->assertSeeTextInOrder(['Daily', 'kept for 11 days', 'Weekly', 'kept for 6 weeks', 'Monthly', 'kept for 9 months']);
});

test('the backups section is closed to people outside the site', function (): void {
    Site::factory()->create(['slug' => 'demo']);

    $this->actingAs(User::factory()->create())->get('/sites/demo/backups')->assertForbidden();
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
        ->get('/sites/demo/backups?env=main')
        ->assertOk()
        ->assertSee('The Pod could not take the backup: files archive: exit 2: disk full');
});

test('a failed backup with no recorded reason says so', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'demo']);
    $env = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);
    Backup::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'manual', 'status' => 'failed', 'storage_disk' => 'local']);

    $this->actingAs($user)
        ->get('/sites/demo/backups?env=main')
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
