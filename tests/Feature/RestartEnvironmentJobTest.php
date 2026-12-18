<?php

use App\Jobs\RestartEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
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

    (new RestartEnvironmentJob($env->id, $action->id, 'Restarted.', 'Failed.'))->handle($provisioner);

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
