<?php

use App\Jobs\CreateEnvironmentJob;
use App\Jobs\ProvisionSiteJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use App\Services\GitHubService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

/** @return array{User, Site, Environment, Action} */
function previewBeingSetUp(): array
{
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $pod = Server::factory()->create(['capabilities' => ['environment.ensure@1']]);
    $site = Site::factory()->for($user)->create(['slug' => 'acme', 'name' => 'Acme', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production', 'status' => 'active', 'server_path' => 'lifna-acme-main-data']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'new-design', 'name' => 'new-design', 'type' => 'preview', 'status' => 'provisioning', 'server_path' => null, 'server_id' => $pod->id,
    ]);
    $action = app(ActionRecorder::class)->start('provision', $site, $env, null, 'Provisioning new-design environment');

    return [$user, $site, $env, $action];
}

function setupStep(Environment $env, string $status = 'running'): PodJob
{
    return PodJob::create([
        'job_id' => fake()->unique()->uuid(), 'server_id' => $env->server_id, 'environment_id' => $env->id, 'operation' => 'environment.ensure', 'operation_version' => 1,
        'params' => [], 'idempotency_key' => fake()->unique()->uuid(), 'status' => $status, 'timeout_seconds' => 1200, 'expires_at' => now()->addHour(),
        'log' => json_encode(['level' => 'error', 'message' => 'composer install could not resolve acme/theme']) . "\n",
    ]);
}

test('a setup that runs out of time is marked failed and frees its server', function (): void {
    [, , $env, $action] = previewBeingSetUp();
    $step = setupStep($env);
    $job = new CreateEnvironmentJob($env, $action->id);

    $job->failed(new RuntimeException('timed out'));

    expect($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->message)->toContain('did not finish setting up the environment within 28 minutes')
        ->and($action->fresh()->log)->toContain('composer install could not resolve acme/theme')
        ->and($env->fresh()->status)->toBe('failed')
        ->and($step->fresh()->cancel_requested_at)->not->toBeNull()
        ->and($job->timeout)->toBeGreaterThan(660 + 960)
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'));
});

test('a setup the server gave up on shows the server log', function (): void {
    [, , $env, $action] = previewBeingSetUp();
    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function createEnvironment(Site $site, Environment $env): bool
        {
            setupStep($env, 'failed');
            $env->update(['status' => 'failed', 'health_message' => 'No Drupal document root in time']);

            return false;
        }
    });

    CreateEnvironmentJob::dispatchSync($env, $action->id);

    expect($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->message)->toBe('No Drupal document root in time')
        ->and($action->fresh()->steps[0]['status'])->toBe('failed')
        ->and($action->fresh()->log)->toContain('composer install could not resolve acme/theme');
});

test('retrying a failed preview sets up only that preview', function (): void {
    Queue::fake();
    [$user, $site, $env, $action] = previewBeingSetUp();
    $env->update(['status' => 'failed']);
    $action->fail('It stopped.');

    $this->actingAs($user)->post(route('actions.retry', [$site->slug, $action->id]))->assertSessionHas('success');

    Queue::assertPushedOn('provisioning', CreateEnvironmentJob::class);
    Queue::assertNotPushed(ProvisionSiteJob::class);
    expect($site->fresh()->status)->toBe('active')
        ->and($env->fresh()->status)->toBe('provisioning');
});

test('a preview that is already set up is not created again by a retry', function (): void {
    Queue::fake();
    [$user, $site, $env, $action] = previewBeingSetUp();
    $env->update(['status' => 'active', 'server_path' => 'lifna-acme-new-design-data']);
    $action->fail('It stopped.');

    $this->actingAs($user)->post(route('actions.retry', [$site->slug, $action->id]))->assertSessionHas('error');

    Queue::assertNothingPushed();
});

test('cancelling a setup stops it on the server and does not call the preview active', function (): void {
    [$user, $site, $env, $action] = previewBeingSetUp();
    $step = setupStep($env);

    $this->actingAs($user)->post(route('actions.cancel', [$site->slug, $action->id]))->assertSessionHas('success');

    expect($step->fresh()->cancel_requested_at)->not->toBeNull()
        ->and($action->fresh()->status)->toBe('cancelled')
        ->and($env->fresh()->status)->toBe('failed');
});

test('the sweep does not call a preview that was never created active', function (): void {
    [, , $env, $action] = previewBeingSetUp();
    DB::table('actions')->where('id', $action->id)->update(['updated_at' => now()->subHour()]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('failed')
        ->and($env->fresh()->status)->toBe('failed');
});

test('the progress card names the environment being set up', function (): void {
    [, $site, , $action] = previewBeingSetUp();

    $html = view('components.live-action-strip', ['action' => $action->fresh(), 'site' => $site])->render();

    expect($html)->toContain('Setting up new-design')
        ->toContain('Creating the environment')
        ->not->toContain('Deploying Drupal');
});

test('a preview is refused when GitHub has no such branch', function (): void {
    Queue::fake();
    [$user, $site] = previewBeingSetUp();
    $site->update(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $this->mock(GitHubService::class)->shouldReceive('branches')->andReturn(['main', 'site-redesign']);

    $this->actingAs($user)->post(route('environments.create-preview', $site->slug), ['branch' => 'site-update', 'source' => 'main'])
        ->assertSessionHasErrors(['branch' => "GitHub has no branch called 'site-update'. Push it to GitHub first, then choose it from the list."]);
    expect($site->environments()->where('branch', 'site-update')->exists())->toBeFalse();

    $this->actingAs($user)->post(route('environments.create-preview', $site->slug), ['branch' => 'site-redesign', 'source' => 'main'])
        ->assertRedirect(route('environments.show', [$site->slug, 'site-redesign']));
});

test('a preview still goes ahead when GitHub cannot be asked', function (): void {
    Queue::fake();
    [$user, $site] = previewBeingSetUp();
    $site->update(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $this->mock(GitHubService::class)->shouldReceive('branches')->andThrow(new RuntimeException('GitHub is down'));

    $this->actingAs($user)->post(route('environments.create-preview', $site->slug), ['branch' => 'site-update', 'source' => 'main'])
        ->assertRedirect(route('environments.show', [$site->slug, 'site-update']));
});

test('the develop branch is made before its environment clones it', function (): void {
    [, , $env, $action] = previewBeingSetUp();
    $env->update(['type' => 'development', 'branch' => 'develop']);
    $provisioner = new class extends MockSiteProvisioningService
    {
        /** @var list<string> */
        public array $order = [];

        public function createBranch(Site $site, string $branch, string $from = 'main'): bool
        {
            $this->order[] = "branch {$branch}";

            return true;
        }

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->order[] = 'environment';

            return true;
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);
    Queue::fake();

    app()->call([new CreateEnvironmentJob($env, $action->id), 'handle']);

    expect($provisioner->order)->toBe(['branch develop', 'environment']);
});

test('a preview branch is picked from the free branches on GitHub, never typed', function (): void {
    [$user, $site, $env] = previewBeingSetUp();
    $env->update(['branch' => 'new-design']);
    $site->productionEnvironment->update(['branch' => 'main']);
    $site->update(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_develop_branch' => 'develop']);
    $branches = ['main', 'develop', 'new-design', 'pilot/security/run-1', 'site-redesign'];
    $this->mock(GitHubService::class)->shouldReceive('branches')->andReturnUsing(function () use (&$branches): array {
        return $branches;
    })->shouldReceive('ensurePushWebhookForSite')->andReturnTrue();
    $page = fn (): string => (string) $this->actingAs($user)->get(route('sites.environments', $site->slug))->assertOk()->getContent();

    $html = $page();
    preg_match_all('/role="option"[^>]*data-value="([^"]+)"/', $html, $options);
    expect($options[1])->toBe(['site-redesign'])
        ->and($html)->not->toMatch('/<input(?=[^>]*type="text")(?=[^>]*name="branch")/');

    $this->actingAs($user)->post(route('environments.create-preview', $site->slug), ['source' => 'main'])
        ->assertSessionHasErrors(['branch' => 'Choose a branch from the list.']);

    $branches = ['main', 'new-design'];
    expect($page())->toContain('There is no other branch to preview.')->not->toContain('data-add-preview');

    // Otherwise Lifna asks the running production site for its branches instead.
    $site->productionEnvironment->update(['status' => 'stopped']);
    $branches = [];
    expect($page())->toContain('Lifna couldn&#039;t read this site&#039;s branches.')->not->toContain('data-add-preview');
});
