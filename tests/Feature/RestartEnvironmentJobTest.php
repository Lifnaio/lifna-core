<?php

use App\Enums\PilotTaskState;
use App\Jobs\RestartEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Services\EnvironmentService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

function restartSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create([
        'slug' => 'security-3',
        'name' => 'security-3',
        'server_path' => 'lifna-site-security-3-data',
        'status' => 'active',
    ]);

    return [$user, $site, $env];
}

function runningRestartAction(Site $site, Environment $env, User $user): Action
{
    $action = app(App\Services\ActionRecorder::class)->start('restart', $site, $env, $user, 'Auto-restart security-3 (site access settings change)');
    $action->setSteps(RestartEnvironmentJob::STEPS);
    $action->startStep('recreate', 10, 'Recreating security-3 with the new settings...');

    return $action;
}

test('saving site access settings queues the restart instead of running it in the request', function (): void {
    Queue::fake();
    [$user, $site, $env] = restartSite();

    $this->actingAs($user)->post(route('sites.access.save', $site->slug), [
        'hide_from_search_engines' => '1',
        'access_allowed_ips' => '',
    ])->assertRedirect();

    $action = $site->actions()->where('type', 'restart')->sole();
    expect($action->status)->toBe('pending')
        ->and($action->message)->toBe('Restart queued.')
        ->and(collect($action->steps)->pluck('key')->all())->toBe(['recreate', 'health'])
        ->and(collect($action->steps)->pluck('status')->unique()->all())->toBe(['pending']);

    Queue::assertPushedOn('provisioning', RestartEnvironmentJob::class, fn (RestartEnvironmentJob $job): bool => $job->environmentId === $env->id && $job->actionId === $action->id);
});

test('a queued restart walks through its steps and succeeds', function (): void {
    [$user, $site, $env] = restartSite();

    app(EnvironmentService::class)->restartAll($site, 'site access settings change', $user);

    $action = $site->actions()->where('type', 'restart')->sole();
    expect($action->status)->toBe('success')
        ->and($action->message)->toBe('Restarted security-3 after site access settings change.')
        ->and(collect($action->steps)->pluck('status')->all())->toBe(['success', 'success'])
        ->and($env->fresh()->status)->toBe('active');
});

test('a failed health check after a restart is a warning, not a failure', function (): void {
    [$user, $site, $env] = restartSite();
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runHealthCheck(Environment $env): array
        {
            return ['success' => false, 'message' => 'HTTP 503'];
        }
    });

    app(EnvironmentService::class)->restartAll($site, 'email config change', $user);

    $action = $site->actions()->where('type', 'restart')->sole();
    expect($action->status)->toBe('success')
        ->and(collect($action->steps)->pluck('status')->all())->toBe(['success', 'warning'])
        ->and($action->log)->toContain('Health check: HTTP 503');
});

test('a restart that cannot recreate the container fails on the recreate step', function (): void {
    [$user, $site, $env] = restartSite();
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function createEnvironment(Site $site, Environment $env): bool
        {
            $env->update(['status' => 'failed', 'health_message' => 'Pod did not answer']);

            return false;
        }
    });

    app(EnvironmentService::class)->restartAll($site, 'site access settings change', $user);

    $action = $site->actions()->where('type', 'restart')->sole();
    expect($action->status)->toBe('failed')
        ->and($action->message)->toBe('Pod did not answer')
        ->and(collect($action->steps)->pluck('status')->all())->toBe(['failed', 'pending']);
});

test('a restart that times out is marked failed instead of hanging', function (): void {
    [$user, $site, $env] = restartSite();
    $action = runningRestartAction($site, $env, $user);

    $job = new RestartEnvironmentJob($env->id, $action->id, 'Restarted.', 'Auto-restart failed after site access settings change.');
    $job->failed(new RuntimeException('timed out'));

    expect($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->message)->toBe('Auto-restart failed after site access settings change. The restart did not finish within 25 minutes.')
        ->and(collect($action->fresh()->steps)->pluck('status')->all())->toBe(['failed', 'pending'])
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'));
});

test('a cancelled restart is not run when the worker picks it up', function (): void {
    [$user, $site, $env] = restartSite();
    $action = runningRestartAction($site, $env, $user);
    $action->update(['status' => 'cancelled']);
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldNotReceive('createEnvironment');

    (new RestartEnvironmentJob($env->id, $action->id, 'Restarted.', 'Failed.'))->handle($provisioner, app(EnvironmentService::class));

    expect($action->fresh()->status)->toBe('cancelled');
});

test('the live card says a restart is restarting, not deploying', function (): void {
    [$user, $site, $env] = restartSite();
    $action = runningRestartAction($site, $env, $user);

    $html = view('components.live-action-strip', ['action' => $action->fresh(), 'site' => $site])->render();

    expect($html)->toContain('Restarting security-3')
        ->not->toContain('Deploying to security-3')
        ->toContain('Recreating the environment with the new settings')
        ->toContain('Checking the site responds');
});

test('a settings change leaves paused and unfinished security previews alone', function (): void {
    Queue::fake();
    [$user, $site, $env] = restartSite();
    $preview = fn (string $slug, string $status): Environment => Environment::factory()->for($site)->create(['slug' => $slug, 'type' => 'update', 'status' => $status, 'server_path' => "lifna-site-{$slug}-data"]);
    $paused = $preview('security-11', 'paused');
    $building = $preview('security-12', 'syncing');
    $started = $preview('security-13', 'active');
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'state' => PilotTaskState::EnvironmentBuilding, 'branch' => 'pilot/a', 'environment_id' => $building->id]);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'state' => PilotTaskState::ReadyForReview, 'branch' => 'pilot/b', 'environment_id' => $started->id]);

    app(EnvironmentService::class)->restartAll($site, 'email config change', $user);

    expect($site->actions()->where('type', 'restart')->pluck('environment_id')->sort()->values()->all())->toBe([$env->id, $started->id])
        ->and($paused->fresh()->status)->toBe('paused');
});

test('a restart that was already queued does not start a preview paused since', function (): void {
    [$user, $site, $env] = restartSite();
    $env->update(['type' => 'update', 'status' => 'paused']);
    $action = app(App\Services\ActionRecorder::class)->start('restart', $site, $env, $user, 'Auto-restart security-3');
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldNotReceive('createEnvironment');

    (new RestartEnvironmentJob($env->id, $action->id, 'Restarted.', 'Failed.'))->handle($provisioner, app(EnvironmentService::class));

    expect($env->fresh()->status)->toBe('paused')
        ->and($action->fresh()->status)->toBe('success')
        ->and($action->fresh()->message)->toContain('was not restarted');
});

test('changing variables queues the restart instead of running it in the request', function (string $change): void {
    Queue::fake();
    [$user, $site, $env] = restartSite();
    $env->update(['deploy_mode' => $change === 'apply' ? 'manual' : 'auto']);
    $env->setEnvVarsAttribute(['OLD_KEY' => 'one']);
    $env->setPendingEnvVarsAttribute($change === 'apply' ? ['NEW_KEY' => 'two'] : null);
    $env->save();
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldNotReceive('createEnvironment');
    app()->instance(SiteProvisioningService::class, $provisioner);
    $parameters = [$site->slug, $env->slug];

    $this->actingAs($user);
    $response = match ($change) {
        'apply' => $this->post(route('environments.apply-pending-env-vars', $parameters)),
        'bulk' => $this->post(route('environments.bulk-env-vars', $parameters), ['env_text' => 'NEW_KEY=two', 'replace' => '1', 'confirm_removals' => '1']),
        'set' => $this->post(route('environments.set-env-var', $parameters), ['key' => 'NEW_KEY', 'value' => 'two']),
        'delete' => $this->delete(route('environments.delete-env-var', [...$parameters, 'OLD_KEY'])),
    };
    $response->assertRedirect()->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'security-3 is restarting'));

    $action = $site->actions()->where('type', 'env_var_change')->sole();
    expect($action->status)->toBe('pending')
        ->and($env->fresh()->getPendingEnvVarsDecrypted())->toBeNull()
        ->and($env->fresh()->getEnvVarsDecrypted())->toBe(match ($change) {
            'set' => ['OLD_KEY' => 'one', 'NEW_KEY' => 'two'],
            'delete' => [],
            default => ['NEW_KEY' => 'two'],
        });
    Queue::assertPushedOn('provisioning', RestartEnvironmentJob::class, fn (RestartEnvironmentJob $job): bool => $job->environmentId === $env->id && $job->actionId === $action->id);
})->with(['apply', 'bulk', 'set', 'delete']);

test('waiting variables stay waiting when the restart cannot be queued', function (): void {
    [$user, $site, $env] = restartSite();
    $env->update(['deploy_mode' => 'manual']);
    $env->setEnvVarsAttribute(['OLD_KEY' => 'one']);
    $env->setPendingEnvVarsAttribute(['NEW_KEY' => 'two']);
    $env->save();
    $dispatcher = Mockery::mock(Illuminate\Contracts\Bus\Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('Connection timed out'));
    app()->instance(Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);

    $this->actingAs($user)->post(route('environments.apply-pending-env-vars', [$site->slug, $env->slug]))
        ->assertRedirect()->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'keeps its current variables'));

    expect($env->fresh()->getEnvVarsDecrypted())->toBe(['OLD_KEY' => 'one'])
        ->and($env->fresh()->getPendingEnvVarsDecrypted())->toBe(['NEW_KEY' => 'two'])
        ->and($site->actions()->where('type', 'env_var_change')->sole()->status)->toBe('failed');
});

test('variables for an environment that is not set up yet are saved without a restart', function (): void {
    Queue::fake();
    [$user, $site, $env] = restartSite();
    $env->update(['server_path' => null, 'status' => 'provisioning', 'deploy_mode' => 'auto']);

    $this->actingAs($user)->post(route('environments.set-env-var', [$site->slug, $env->slug]), ['key' => 'NEW_KEY', 'value' => 'two'])
        ->assertRedirect()->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'when it is set up'));

    expect($env->fresh()->getEnvVarsDecrypted())->toBe(['NEW_KEY' => 'two'])
        ->and($env->fresh()->status)->toBe('provisioning');
    Queue::assertNotPushed(RestartEnvironmentJob::class);
});

test('the live card says a variables change is restarting, not deploying', function (): void {
    [$user, $site, $env] = restartSite();
    $action = runningRestartAction($site, $env, $user);
    $action->update(['type' => 'env_var_change']);

    $html = view('components.live-action-strip', ['action' => $action->fresh(), 'site' => $site])->render();

    expect($html)->toContain('Restarting security-3')->not->toContain('Deploying to security-3');
});
