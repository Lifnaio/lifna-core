<?php

use App\Jobs\DeployEnvironmentJob;
use App\Jobs\StartPreviewEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentService;
use App\Services\PreviewLifecycleService;
use App\Services\SiteProvisioningService;
use App\Services\TraefikRouter;
use Illuminate\Support\Facades\Queue;

function autoStopSite(array $attributes = []): Site
{
    return Site::factory()->create(array_merge([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ], $attributes));
}

function runningPreview(Site $site, string $branch, array $attributes = []): Environment
{
    return Environment::factory()->for($site)->create(array_merge([
        'name' => $branch, 'slug' => $branch, 'type' => 'preview', 'branch' => $branch, 'status' => 'active',
    ], $attributes));
}

test('previews stop after an hour by default', function (): void {
    $site = autoStopSite();
    $old = runningPreview($site, 'feature-old', ['created_at' => now()->subMinutes(61)]);
    $fresh = runningPreview($site, 'feature-fresh', ['created_at' => now()->subMinutes(30)]);
    $develop = Environment::factory()->for($site)->create(['slug' => 'develop', 'type' => 'development', 'branch' => 'develop', 'status' => 'active', 'created_at' => now()->subDays(3)]);

    $this->artisan('lifna:stop-expired-previews')->expectsOutput('Stopped 1 preview(s).')->assertSuccessful();

    expect($old->refresh()->status)->toBe('paused')
        ->and($old->health_message)->toBe('Stopped after 1 hour to save resources. Start it again when you need it.')
        ->and($fresh->refresh()->status)->toBe('active')
        ->and($develop->refresh()->status)->toBe('active')
        ->and(Action::where('environment_id', $old->id)->where('status', 'success')->exists())->toBeTrue();
});

test('the hour counts from when a preview was last started', function (): void {
    $site = autoStopSite();
    $restarted = runningPreview($site, 'feature-a', ['created_at' => now()->subDays(2), 'started_at' => now()->subMinutes(20)]);

    $this->artisan('lifna:stop-expired-previews')->assertSuccessful();

    expect($restarted->refresh()->status)->toBe('active')
        ->and($restarted->autoStopsAt()->equalTo($restarted->started_at->copy()->addHour()))->toBeTrue();
});

test('a site can keep previews longer, or keep them running', function (): void {
    $longer = autoStopSite(['preview_auto_stop_minutes' => 240]);
    $kept = autoStopSite(['preview_auto_stop_minutes' => 0]);
    $twoHours = runningPreview($longer, 'feature-a', ['created_at' => now()->subHours(2)]);
    $fiveHours = runningPreview($longer, 'feature-b', ['created_at' => now()->subHours(5)]);
    $forever = runningPreview($kept, 'feature-c', ['created_at' => now()->subDays(9)]);

    $this->artisan('lifna:stop-expired-previews')->expectsOutput('Stopped 1 preview(s).')->assertSuccessful();

    expect($twoHours->refresh()->status)->toBe('active')
        ->and($fiveHours->refresh()->status)->toBe('paused')
        ->and($forever->refresh()->status)->toBe('active')
        ->and($forever->autoStopsAt())->toBeNull();
});

test('a preview that fails to stop stays marked as running', function (): void {
    $site = autoStopSite();
    $env = runningPreview($site, 'feature-a', ['created_at' => now()->subHours(2)]);
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldReceive('pauseEnvironment')->andReturn(['success' => false, 'output' => 'docker stop timed out', 'exit_code' => 1]);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:stop-expired-previews')->expectsOutput('Stopped 0 preview(s).')->assertSuccessful();

    expect($env->refresh()->status)->toBe('active')
        ->and(Action::where('environment_id', $env->id)->value('status'))->toBe('failed');
});

test('owners choose how long previews run in site settings', function (): void {
    $user = User::factory()->create();
    $site = autoStopSite(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('Stop previews after')
        ->assertSee('Keep running');

    $this->actingAs($user)->post(route('sites.previews.save', $site->slug), ['preview_auto_stop_minutes' => 480])
        ->assertRedirect()
        ->assertSessionHas('success', 'Previews now stop after 8 hours.');
    expect($site->refresh()->preview_auto_stop_minutes)->toBe(480);

    $this->actingAs($user)->post(route('sites.previews.save', $site->slug), ['preview_auto_stop_minutes' => 7])
        ->assertSessionHasErrors('preview_auto_stop_minutes');
    expect($site->refresh()->preview_auto_stop_minutes)->toBe(480);
});

test('someone else cannot change a site\'s preview setting', function (): void {
    $site = autoStopSite();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->post(route('sites.previews.save', $site->slug), ['preview_auto_stop_minutes' => 0])
        ->assertForbidden();

    expect($site->refresh()->preview_auto_stop_minutes)->toBe(60);
});

test('a stopped preview can be started from its page and catches up with its branch', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = autoStopSite(['user_id' => $user->id]);
    $env = runningPreview($site, 'feature-a', ['status' => 'paused', 'health_message' => 'Stopped after 1 hour to save resources. Start it again when you need it.']);

    $this->actingAs($user)->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Start preview');

    $this->actingAs($user)->post(route('environments.start', [$site->slug, $env->slug]))->assertRedirect();

    expect($env->refresh()->status)->toBe('provisioning');
    Queue::assertPushed(StartPreviewEnvironmentJob::class, fn (StartPreviewEnvironmentJob $job): bool => $job->environmentId === $env->id);

    $job = new StartPreviewEnvironmentJob($env->id, Action::where('environment_id', $env->id)->latest('id')->value('id'));
    $job->handle(app(SiteProvisioningService::class), app(TraefikRouter::class));

    expect($env->refresh()->status)->toBe('active')
        ->and($env->started_at)->not->toBeNull()
        ->and($env->health_message)->toBeNull();
    Queue::assertPushedOn('deployments', DeployEnvironmentJob::class);
});

test('a running preview shows when it will stop', function (): void {
    $user = User::factory()->create();
    $site = autoStopSite(['user_id' => $user->id]);
    $env = runningPreview($site, 'feature-a', ['created_at' => now()->subMinutes(10)]);

    $this->actingAs($user)->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('stops at')
        ->assertSee($env->autoStopsAt()->format('H:i M j'))
        ->assertDontSee('Start preview');
});

test('a push to a stopped preview is not deployed', function (): void {
    Queue::fake();
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = autoStopSite();
    runningPreview($site, 'feature-a', ['status' => 'paused', 'deploy_mode' => 'auto']);
    $payload = [
        'ref' => 'refs/heads/feature-a',
        'after' => str_repeat('c', 40),
        'repository' => ['full_name' => 'acme/settle-railway'],
        'head_commit' => ['message' => 'Fix search'],
    ];

    $this->postJson(route('api.github.webhook'), $payload, [
        'X-GitHub-Event' => 'push',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'test-github-secret'),
    ])->assertOk()->assertJson(['matched' => 0]);

    Queue::assertNotPushed(DeployEnvironmentJob::class);
});

test('a preview that is not running is not stopped again', function (): void {
    $site = autoStopSite();
    $env = runningPreview($site, 'feature-a', ['status' => 'deploying', 'created_at' => now()->subDay()]);

    expect(app(PreviewLifecycleService::class)->stop($env, null, 'test'))->toBeFalse()
        ->and($env->refresh()->status)->toBe('deploying')
        ->and(Action::where('environment_id', $env->id)->exists())->toBeFalse();
});

test('a start that was queued twice only starts the preview once', function (): void {
    Queue::fake();
    $site = autoStopSite();
    $env = runningPreview($site, 'feature-a', ['status' => 'paused']);
    $lifecycle = app(PreviewLifecycleService::class);

    expect($lifecycle->queueStart($env, null))->not->toBeNull()
        ->and($lifecycle->queueStart($env, null))->toBeNull();
    Queue::assertPushed(StartPreviewEnvironmentJob::class, 1);
});

test('a start job for a preview removed while it waited does nothing', function (): void {
    Queue::fake();
    $site = autoStopSite();
    $env = runningPreview($site, 'feature-a', ['status' => 'paused']);
    $action = app(PreviewLifecycleService::class)->queueStart($env, null);
    $env->update(['status' => 'deleting']);

    (new StartPreviewEnvironmentJob($env->id, $action->id))->handle(app(SiteProvisioningService::class), app(TraefikRouter::class));

    expect($env->refresh()->status)->toBe('deleting')
        ->and($action->refresh()->status)->toBe('cancelled');
    Queue::assertNotPushed(DeployEnvironmentJob::class);
});

test('previews a crashed worker left stopping or starting are recovered', function (): void {
    $site = autoStopSite();
    $stopping = runningPreview($site, 'feature-a', ['status' => 'pausing']);
    $starting = runningPreview($site, 'feature-b', ['status' => 'provisioning', 'started_at' => now()->subDay()]);
    $firstBuild = runningPreview($site, 'feature-c', ['status' => 'provisioning', 'started_at' => null]);
    $recent = runningPreview($site, 'feature-d', ['status' => 'pausing']);
    Environment::query()->whereIn('id', [$stopping->id, $starting->id, $firstBuild->id])->update(['updated_at' => now()->subHour()]);
    Action::create(['site_id' => $site->id, 'environment_id' => $starting->id, 'type' => 'restart', 'status' => 'running', 'started_at' => now()->subHour()]);

    expect(app(PreviewLifecycleService::class)->recoverStuck())->toBe(2);

    expect($stopping->refresh()->status)->toBe('paused')
        ->and($starting->refresh()->status)->toBe('failed')
        ->and($starting->health_message)->toContain('Start it again')
        ->and($firstBuild->refresh()->status)->toBe('provisioning')
        ->and($recent->refresh()->status)->toBe('pausing')
        ->and(Action::where('environment_id', $starting->id)->value('status'))->toBe('failed');
});

test('catching up after a start respects a preview set to manual deploys', function (): void {
    $site = autoStopSite();
    $env = runningPreview($site, 'feature-a', ['status' => 'active', 'deploy_mode' => 'manual']);

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'feature-a', null, 'auto');

    expect($deployment->status)->toBe('queued');
});

test('a new preview waits for someone to deploy its pushes unless the site deploys them automatically', function (bool $autoDeploy, string $mode): void {
    Queue::fake();
    $site = Site::factory()->create(['preview_auto_deploy' => $autoDeploy]);
    Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production']);

    $env = app(App\Services\EnvironmentService::class)->createPreviewEnvironment($site, 'feature/search');

    expect($env->deploy_mode)->toBe($mode);
})->with([
    'manual by default' => [false, 'manual'],
    'automatic when chosen' => [true, 'auto'],
]);

test('preview automation is saved and applied to the previews that already exist', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $preview = Environment::factory()->for($site)->create(['slug' => 'feature-a', 'type' => 'preview', 'deploy_mode' => 'manual']);

    $this->actingAs($user)->post(route('sites.previews.save', $site->slug), [
        'preview_auto_stop_minutes' => 60,
        'preview_automation' => 1,
        'preview_auto_start' => 1,
        'preview_auto_deploy' => 1,
    ])->assertRedirect();

    expect($site->refresh()->preview_auto_start)->toBeTrue()
        ->and($site->preview_auto_deploy)->toBeTrue()
        ->and($site->preview_cleanup_on_close)->toBeFalse()
        ->and($preview->refresh()->deploy_mode)->toBe('auto');

    // The older form without the switches only changes the stop time.
    $this->actingAs($user)->post(route('sites.previews.save', $site->slug), ['preview_auto_stop_minutes' => 120])->assertRedirect();
    expect($site->refresh()->preview_auto_start)->toBeTrue();
});
