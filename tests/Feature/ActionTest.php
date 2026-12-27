<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use Illuminate\Support\Facades\DB;

test('start records a running action with started_at and message', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $action = app(ActionRecorder::class)->start('deploy', $site, $env, $user, 'Deploy main');

    expect($action->status)->toBe('running')
        ->and($action->message)->toBe('Deploy main')
        ->and($action->started_at)->not->toBeNull()
        ->and($action->site_id)->toBe($site->id)
        ->and($action->environment_id)->toBe($env->id)
        ->and($action->user_id)->toBe($user->id)
        ->and($action->log)->toContain('Deploy main');
});

test('progress updates pct + message and appends to log', function (): void {
    $action = app(ActionRecorder::class)->start('sync', null, null, null, 'Starting');
    $action->progress(45, 'Restoring DB');

    $action->refresh();
    expect($action->progress)->toBe(45)
        ->and($action->message)->toBe('Restoring DB')
        ->and($action->log)->toContain('Restoring DB');
});

test('action steps persist their running, completed and failed states', function (): void {
    $action = app(ActionRecorder::class)->start('deploy', null, null, null, 'Queued');
    $action->setSteps([
        ['key' => 'backup', 'label' => 'Creating backup'],
        ['key' => 'health', 'label' => 'Running health checks'],
    ]);
    $action->startStep('backup', 10, 'Creating backup');
    $action->completeStep('backup');
    $action->startStep('health', 95, 'Running health checks');
    $action->fail('Health check failed');

    $steps = $action->fresh()->steps;

    expect($steps[0]['status'])->toBe('success')
        ->and($steps[1]['status'])->toBe('failed');
});

test('operation state follows the durable active step', function (): void {
    $action = app(ActionRecorder::class)->start('deploy', null, null, null, 'Preparing');
    $action->setSteps([['key' => 'health', 'label' => 'Running health checks']]);
    $action->startStep('health', 95, 'Running health checks');

    expect($action->fresh()->operation_state)->toBe('Verifying');
});

test('succeed sets success status, 100%, finished_at, duration', function (): void {
    $action = app(ActionRecorder::class)->start('deploy', null, null, null, 'Deploying');
    sleep(1);
    $action->succeed('Done.');

    $action->refresh();
    expect($action->status)->toBe('success')
        ->and($action->progress)->toBe(100)
        ->and($action->finished_at)->not->toBeNull()
        ->and($action->duration_seconds)->toBeGreaterThanOrEqual(1)
        ->and($action->log)->toContain('Done.');
});

test('fail sets failed status and truncates very long messages', function (): void {
    $action = app(ActionRecorder::class)->start('sync', null, null, null, 'Starting');
    $action->fail(str_repeat('x', 10000));

    $action->refresh();
    expect($action->status)->toBe('failed')
        ->and(strlen($action->message))->toBeLessThanOrEqual(500)
        ->and($action->finished_at)->not->toBeNull();
});

test('isRunning returns true while pending or running', function (): void {
    $action = app(ActionRecorder::class)->start('deploy', null, null, null, 'Working');
    expect($action->isRunning())->toBeTrue();

    $action->update(['status' => 'pending']);
    expect($action->fresh()->isRunning())->toBeTrue();

    $action->succeed();
    expect($action->fresh()->isRunning())->toBeFalse();
});

test('typeLabel humanises the type slug', function (): void {
    $action = app(ActionRecorder::class)->start('env_var_change', null, null, null, '');
    expect($action->type_label)->toBe('Env var change');
});

test('successful activity icons use type-specific colour cues', function (): void {
    $deploy = Action::create([
        'type' => 'deploy',
        'status' => 'success',
        'progress' => 100,
        'started_at' => now(),
    ]);
    $ssl = Action::create([
        'type' => 'ssl',
        'status' => 'success',
        'progress' => 100,
        'started_at' => now(),
    ]);
    $failed = Action::create([
        'type' => 'deploy',
        'status' => 'failed',
        'progress' => 100,
        'started_at' => now(),
    ]);

    expect($deploy->activity_icon)->toBe('lucide:rocket')
        ->and($deploy->icon_tone)->toBe('purple')
        ->and($ssl->activity_icon)->toBe('lucide:shield-check')
        ->and($ssl->icon_tone)->toBe('emerald')
        ->and($failed->activity_icon)->toBe('lucide:x-circle')
        ->and($failed->icon_tone)->toBe('failed');
});

test('running action detail page polls the json endpoint', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $action = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'provision',
        'status' => 'running',
        'progress' => 35,
        'message' => 'Creating production environment...',
        'log' => 'Starting provisioning...',
        'started_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('actions.show', [$site->slug, $action->id]))
        ->assertOk()
        ->assertSee('data-action-detail', false)
        ->assertSee(route('actions.json', [$site->slug, $action->id]), false)
        ->assertSee('fetch(pollUrl', false)
        ->assertDontSee('http-equiv="refresh"', false);
});

test('activity index shows all site activity and filters server side', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'name' => 'main']);
    $otherSite = Site::factory()->create();

    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'success',
        'message' => 'Deploy completed successfully.',
        'started_at' => now()->subHour(),
    ]);
    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'cron',
        'status' => 'failed',
        'message' => 'drush cron failed.',
        'started_at' => now()->subMinutes(10),
    ]);
    Action::create([
        'site_id' => $otherSite->id,
        'type' => 'cron',
        'status' => 'failed',
        'message' => 'Other site activity.',
        'started_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('actions.index', $site->slug))
        ->assertOk()
        ->assertSee('Activity')
        ->assertSee('Deploy completed successfully.')
        ->assertSee('drush cron failed.')
        ->assertDontSee('Other site activity.');

    $this->actingAs($user)
        ->get(route('actions.index', [$site->slug, 'activity_filter' => 'cron']))
        ->assertOk()
        ->assertSee('drush cron failed.')
        ->assertDontSee('Deploy completed successfully.');
});

test('commit subject uses the pull request title for github merge commits', function (): void {
    $action = new Action([
        'type' => 'code_push',
        'status' => 'success',
        'message' => "Merge pull request #3 from c-archer/pilot/security/run-549\n\nSecurity: update twig/twig, drupal/core",
    ]);

    expect($action->commit_subject)->toBe('#3 Security: update twig/twig, drupal/core');
});

test('commit subject keeps the first line of an ordinary commit message', function (): void {
    $action = new Action(['type' => 'deploy', 'status' => 'success', 'metadata' => ['commit_message' => "Fix footer\n\nLonger body"]]);

    expect($action->commit_subject)->toBe('Fix footer');
});

test('activity detail hides messages that repeat the title and meta row', function (): void {
    $deploy = new Action(['type' => 'deploy', 'status' => 'success', 'message' => 'Deploy main to main completed in 63s.']);
    $cron = new Action(['type' => 'cron', 'status' => 'success', 'message' => 'Cron ran for jane/main.']);
    $failed = new Action(['type' => 'cron', 'status' => 'failed', 'message' => 'Drush command terminated abnormally.']);
    $backup = new Action(['type' => 'backup', 'status' => 'success', 'message' => 'Backup completed.']);

    expect($deploy->activity_detail)->toBeNull()
        ->and($cron->activity_detail)->toBeNull()
        ->and($backup->activity_detail)->toBeNull()
        ->and($failed->activity_detail)->toBe('Drush command terminated abnormally.');
});

test('duration label formats seconds and minutes and skips code pushes', function (): void {
    expect((new Action(['type' => 'deploy', 'duration_seconds' => 63]))->duration_label)->toBe('1m 3s')
        ->and((new Action(['type' => 'cron', 'duration_seconds' => 4]))->duration_label)->toBe('4s')
        ->and((new Action(['type' => 'code_push', 'duration_seconds' => 0]))->duration_label)->toBeNull();
});

test('a queued action says what it is waiting behind and stays quiet once nothing is ahead', function (): void {
    config(['queue.default' => 'database', 'lifna.worker_queues' => 'provisioning,default']);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $action = Action::create(['site_id' => $site->id, 'user_id' => $user->id, 'type' => 'provision', 'status' => 'pending', 'message' => 'Provisioning queued.', 'started_at' => now()]);
    $job = fn (string $queue, ?int $reservedAt): array => ['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'reserved_at' => $reservedAt, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()];
    DB::table('jobs')->insert([
        $job('default', now()->getTimestamp()),
        $job('provisioning', null),
        $job('provisioning', null),
        $job('provisioning', null),
        // Served by another worker, so it does not hold this action up.
        $job('security-updates', now()->getTimestamp()),
        // Served after provisioning, so these wait for this action rather than the other way round.
        $job('default', null),
        $job('default', null),
    ]);

    $note = 'Waiting for a free worker: 1 job is running and 2 are queued ahead. This starts by itself when its turn comes.';
    $this->actingAs($user)->getJson(route('actions.json', [$site->slug, $action->id]))->assertOk()->assertJsonPath('queue_note', $note);
    expect(view('components.live-action-strip', ['action' => $action, 'site' => $site])->render())->toContain($note);

    DB::table('jobs')->whereNotNull('reserved_at')->delete();
    DB::table('jobs')->where('queue', 'provisioning')->limit(2)->delete();
    $this->actingAs($user)->getJson(route('actions.json', [$site->slug, $action->id]))->assertOk()->assertJsonPath('queue_note', null);

    $action->update(['status' => 'running']);
    expect(app(App\Services\QueueBacklog::class)->note($action))->toBeNull();
});
