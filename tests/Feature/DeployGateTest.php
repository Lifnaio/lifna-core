<?php

use App\Jobs\ReleaseDeploymentQueueJob;
use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;

test('auto-triggered deploy on a manual env queues instead of running', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'deploy_mode' => 'manual',
        'branch' => 'main',
    ]);

    $deployment = app(DeploymentService::class)->deploy(
        site: $site,
        env: $env,
        branch: 'main',
        triggeredBy: null,
        trigger: 'auto',
        commitHash: 'abc123',
        commitMessage: 'feat: new thing',
    );

    expect($deployment->status)->toBe('queued');
    expect($deployment->commit_hash)->toBe('abc123');
    expect($deployment->started_at)->toBeNull();
});

test('auto-triggered deploy on an auto env runs immediately', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'deploy_mode' => 'auto',
        'branch' => 'develop',
    ]);

    $deployment = app(DeploymentService::class)->deploy(
        site: $site, env: $env, branch: 'develop', trigger: 'auto',
    );

    expect($deployment->status)->not->toBe('queued');
    expect($deployment->started_at)->not->toBeNull();
});

test('user-initiated deploy always runs even on a manual env', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'deploy_mode' => 'manual']);
    $user = User::factory()->create();

    $deployment = app(DeploymentService::class)->deploy(
        site: $site, env: $env, branch: $env->branch, triggeredBy: $user, trigger: 'manual',
    );

    expect($deployment->status)->not->toBe('queued');
});

test('flushQueue runs the newest queued deployment and cancels older ones', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id, 'deploy_mode' => 'manual', 'type' => 'production',
    ]);

    $svc = app(DeploymentService::class);
    $oldest = $svc->deploy($site, $env, 'main', null, 'auto', commitHash: 'old1');
    $middle = $svc->deploy($site, $env, 'main', null, 'auto', commitHash: 'old2');
    $latest = $svc->deploy($site, $env, 'main', null, 'auto', commitHash: 'new3');
    foreach ([$oldest, $middle, $latest] as $deployment) {
        Action::create([
            'site_id' => $site->id,
            'environment_id' => $env->id,
            'type' => 'code_push',
            'status' => 'success',
            'progress' => 100,
            'message' => 'Push received from GitHub.',
            'metadata' => [
                'commit_hash' => $deployment->commit_hash,
                'deployment_status' => 'queued',
                'deployment_id' => $deployment->id,
            ],
            'started_at' => now(),
            'finished_at' => now(),
            'duration_seconds' => 0,
        ]);
    }

    $released = $svc->flushQueue($env, User::factory()->create());

    expect($released->id)->toBe($latest->id);
    expect($released->status)->not->toBe('queued');

    $cancelled = Deployment::whereIn('commit_hash', ['old1', 'old2'])->get();
    expect($cancelled->pluck('status')->toArray())->each->toBe('cancelled');
    expect(Action::where('metadata->commit_hash', 'new3')->first()->metadata['deployment_status'])->toBe('deployed');
    expect(Action::where('metadata->commit_hash', 'old1')->first()->metadata['deployment_status'])->toBe('superseded');
    expect(Action::where('metadata->commit_hash', 'old2')->first()->metadata['deployment_status'])->toBe('superseded');
});

test('flushQueue returns null when there is nothing to release', function (): void {
    $env = Environment::factory()->create();
    expect(app(DeploymentService::class)->flushQueue($env))->toBeNull();
});

test('flushQueue records an unexpected deploy error instead of throwing', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'deploy_mode' => 'manual',
        'status' => 'active',
    ]);
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runComposerInstall(Environment $env): array
        {
            throw new RuntimeException('Provisioner stopped unexpectedly');
        }
    });

    $queued = app(DeploymentService::class)->deploy($site, $env, 'main', null, 'auto');
    $released = app(DeploymentService::class)->flushQueue($env);
    $action = $site->actions()->where('type', 'deploy')->latest('id')->first();

    expect($released->id)->toBe($queued->id)
        ->and($released->status)->toBe('failed')
        ->and($released->log)->toContain('Provisioner stopped unexpectedly')
        ->and($env->fresh()->status)->toBe('failed')
        ->and($action->status)->toBe('failed');
});

test('release queue endpoint dispatches the deployment outside the web request', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'deploy_mode' => 'manual',
    ]);
    app(DeploymentService::class)->deploy($site, $env, 'main', null, 'auto');

    $response = $this->actingAs($user)->post(route('deployments.release-queue', [
        $site->slug,
        $env->slug,
    ]));

    $response->assertRedirect();
    $response->assertSessionHas('success', "Queued deployment release for {$env->name}.");
    Queue::assertPushedOn('deployments', ReleaseDeploymentQueueJob::class);
    expect($env->queuedDeployments()->count())->toBe(1);
});

test('environment page polls and renders newly queued deployments', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'deploy_mode' => 'manual',
    ]);

    $page = $this->actingAs($user)->get(route('environments.show', [$site->slug, $env->slug]));

    $page->assertOk()
        ->assertSee('data-deployment-queue', false)
        ->assertSee(route('deployments.queue-status', [$site->slug, $env->slug]), false)
        ->assertSee('window.lifnaWhenAwake(refreshQueue, 5000)', false)
        ->assertSee('data-poll-guard', false)
        ->assertDontSee('ready to deploy');

    app(DeploymentService::class)->deploy(
        $site,
        $env,
        'main',
        null,
        'auto',
        commitHash: 'abc1234',
        commitMessage: 'feat: translate the timetable',
    );

    $this->get(route('deployments.queue-status', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('1 change ready to deploy')
        ->assertSee('abc1234')
        ->assertSee('feat: translate the timetable');
});

test('queue status endpoint is restricted to users who can view the site', function (): void {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $this->actingAs($otherUser)
        ->get(route('deployments.queue-status', [$site->slug, $env->slug]))
        ->assertForbidden();
});

test('release queue opens the deploy action up front so the progress card renders immediately', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'deploy_mode' => 'manual', 'status' => 'active']);
    app(DeploymentService::class)->deploy($site, $env, 'main', null, 'auto');

    $response = $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json'])
        ->post(route('deployments.release-queue', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertJsonPath('message', 'Deployment accepted. Progress will appear below.');

    $action = Action::find($response->json('action_id'));

    expect($action->type)->toBe('deploy')
        ->and($action->status)->toBe('pending')
        ->and($action->metadata['trigger'])->toBe('manual')
        ->and($env->fresh()->status)->toBe('deploying')
        ->and($response->json('status_html'))->toContain('data-live-action')
        ->and($response->json('status_html'))->toContain('Creating pre-deployment backup');
    Queue::assertPushedOn('deployments', ReleaseDeploymentQueueJob::class);
});

test('release queue refuses to start a second deployment while one is active', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'deploy_mode' => 'manual']);
    app(DeploymentService::class)->deploy($site, $env, 'main', null, 'auto');
    Action::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'deploy', 'status' => 'running', 'started_at' => now()]);

    $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json'])
        ->post(route('deployments.release-queue', [$site->slug, $env->slug]))
        ->assertConflict()
        ->assertJsonPath('message', 'A deployment is already in progress.');

    Queue::assertNotPushed(ReleaseDeploymentQueueJob::class);
});

test('flushQueue runs the release on the action opened by the controller', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'deploy_mode' => 'manual', 'type' => 'production']);
    $svc = app(DeploymentService::class);
    $svc->deploy($site, $env, 'main', null, 'auto', commitHash: 'abc1234');
    $action = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'deploy',
        'status' => 'pending',
        'metadata' => ['branch' => 'main', 'trigger' => 'manual'],
        'started_at' => now(),
    ]);

    $svc->flushQueue($env, null, $action->id);

    expect($site->actions()->where('type', 'deploy')->count())->toBe(1)
        ->and($action->fresh()->status)->not->toBe('pending')
        ->and($action->fresh()->metadata['trigger'])->toBe('manual');
});

test('flushQueue cancels the opened action when the queue was already emptied', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'status' => 'deploying']);
    $action = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'deploy',
        'status' => 'pending',
        'started_at' => now(),
    ]);

    expect(app(DeploymentService::class)->flushQueue($env, null, $action->id))->toBeNull()
        ->and($action->fresh()->status)->toBe('cancelled')
        ->and($env->fresh()->status)->toBe('active');
});

test('queued deploy button is disabled while a deployment is running', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'deploy_mode' => 'manual']);
    app(DeploymentService::class)->deploy($site, $env, 'main', null, 'auto');

    $this->actingAs($user)
        ->get(route('deployments.queue-status', [$site->slug, $env->slug]))
        ->assertSee('data-deploy-form', false)
        ->assertSee('Deploy now');

    Action::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'deploy', 'status' => 'running', 'started_at' => now()]);

    $this->get(route('deployments.queue-status', [$site->slug, $env->slug]))
        ->assertSee('Deploy in progress')
        ->assertDontSee('Deploy now');
});
