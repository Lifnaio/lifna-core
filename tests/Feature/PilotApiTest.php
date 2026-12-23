<?php

use App\Enums\PilotTaskState;
use App\Jobs\CreateEnvironmentJob;
use App\Jobs\StartPreviewEnvironmentJob;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\McpClient;
use App\Models\McpGrant;
use App\Models\McpToolCall;
use App\Models\PilotTask;
use App\Models\PreviewRequest;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Services\Mcp\McpOAuthService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

const PILOT_REDIRECT = 'https://pilot.example/integrations/lifna-core/callback';

function pilotPullRequest(object $test, array $overrides = []): Illuminate\Testing\TestResponse
{
    $payload = array_replace_recursive([
        'action' => 'opened',
        'number' => 12,
        'repository' => ['full_name' => 'acme/site'],
        'pull_request' => [
            'head' => ['ref' => 'pilot/12-fix-search', 'sha' => str_repeat('b', 40), 'repo' => ['full_name' => 'acme/site']],
            'user' => ['login' => 'lifna-pilot[bot]'],
        ],
    ], $overrides);

    return $test->postJson(route('api.github.webhook'), $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'test-github-secret'),
    ]);
}

function pilotToken(User $user, McpClient $client, array $scopes = [McpGrant::SCOPE_READ], ?array $siteIds = null): string
{
    $oauth = app(McpOAuthService::class);
    $verifier = Str::random(64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $code = $oauth->issueCode($user, $client, PILOT_REDIRECT, $challenge, $scopes, $siteIds, false);

    return $oauth->exchangeCode($code, $client->client_id, PILOT_REDIRECT, $verifier)['access_token'];
}

function pilotSite(User $user, array $attributes = []): Site
{
    $site = Site::factory()->for($user)->create(array_merge([
        'slug' => 'acme',
        'name' => 'Acme',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/site.git',
        // Most tests here follow a pull request into a preview, which a site has to opt in to.
        'preview_auto_start' => true,
    ], $attributes));
    Environment::factory()->for($site)->create(['slug' => 'main', 'name' => 'Production', 'type' => 'production', 'branch' => 'main', 'deploy_mode' => 'manual']);

    return $site;
}

beforeEach(function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    config()->set('lifna.pilot.github_logins', ['lifna-pilot[bot]']);
    $this->user = User::factory()->create(['account_type' => 'customer']);
    $this->site = pilotSite($this->user);
    $this->client = app(McpOAuthService::class)->registerClient('Lifna Pilot', [PILOT_REDIRECT]);
    $this->read = pilotToken($this->user, $this->client);
    $this->previews = pilotToken($this->user, $this->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_PREVIEWS]);
});

test('the Pilot API needs a valid access token', function (): void {
    $this->getJson(route('api.pilot.sites.index'))->assertStatus(401)->assertJson(['error' => 'invalid_token']);
    $this->withToken('lmcp_not-a-token')->getJson(route('api.pilot.sites.index'))->assertStatus(401);
});

test('Pilot only sees the sites of the person who connected it', function (): void {
    $other = User::factory()->create(['account_type' => 'customer']);
    pilotSite($other, ['slug' => 'someone-else', 'name' => 'Someone else']);

    $this->withToken($this->read)->getJson(route('api.pilot.sites.index'))
        ->assertOk()
        ->assertJsonCount(1, 'sites')
        ->assertJsonPath('sites.0.slug', 'acme')
        ->assertJsonPath('sites.0.repository', ['full_name' => 'acme/site', 'default_branch' => 'main', 'hosted_on' => 'github']);

    $this->withToken($this->read)->getJson(route('api.pilot.sites.show', 'someone-else'))
        ->assertNotFound()
        ->assertJson(['error' => 'not_found']);
});

test('a grant limited to some sites hides the others', function (): void {
    $second = pilotSite($this->user, ['slug' => 'second', 'name' => 'Second']);
    $token = pilotToken($this->user, $this->client, [McpGrant::SCOPE_READ], [$second->id]);

    $this->withToken($token)->getJson(route('api.pilot.sites.index'))->assertOk()->assertJsonCount(1, 'sites')->assertJsonPath('sites.0.slug', 'second');
    $this->withToken($token)->getJson(route('api.pilot.sites.show', 'acme'))->assertNotFound();
});

test('a site shows its environments, latest deploy and preview settings', function (): void {
    $prod = $this->site->environments()->where('slug', 'main')->first();
    Deployment::create(['site_id' => $this->site->id, 'environment_id' => $prod->id, 'branch' => 'main', 'commit_hash' => str_repeat('a', 40), 'status' => 'success', 'trigger' => 'manual', 'log' => 'ok']);

    $this->withToken($this->read)->getJson(route('api.pilot.sites.show', 'acme'))
        ->assertOk()
        ->assertJsonPath('site.previews', ['limit' => config('lifna.max_preview_environments'), 'in_use' => 0, 'stop_after_minutes' => 60])
        ->assertJsonPath('site.environments.0.slug', 'main')
        ->assertJsonPath('site.environments.0.latest_deployment.commit_sha', str_repeat('a', 40));
});

test('a deployment log comes back redacted', function (): void {
    $prod = $this->site->environments()->where('slug', 'main')->first();
    $deployment = Deployment::create(['site_id' => $this->site->id, 'environment_id' => $prod->id, 'branch' => 'main', 'status' => 'failed', 'trigger' => 'manual', 'log' => 'composer failed with ghp_' . str_repeat('x', 36) . "\n"]);

    $log = $this->withToken($this->read)->getJson(route('api.pilot.deployments.show', ['acme', $deployment->id]))
        ->assertOk()
        ->assertJsonPath('deployment.status', 'failed')
        ->json('deployment.log');

    expect($log)->toContain('composer failed')->not->toContain('ghp_xxxx');
});

test('security update runs include why a run stopped for review', function (): void {
    $audit = $this->site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    $finding = SecurityFinding::create(['site_id' => $this->site->id, 'security_audit_id' => $audit->id, 'package' => 'drupal/core', 'advisory_id' => 'SA-CORE-2026-004', 'severity' => 'critical', 'status' => 'actionable', 'detected_at' => now()]);
    $task = PilotTask::create(['site_id' => $this->site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id, 'state' => PilotTaskState::NeedsReview, 'branch' => 'lifna/security/run-1']);
    $task->events()->create(['site_id' => $this->site->id, 'type' => 'task_state_changed', 'status' => PilotTaskState::NeedsReview->value, 'message' => 'Only fixed in 11.x, and other packages require the current major.']);

    $this->withToken($this->read)->getJson(route('api.pilot.security-update-runs.index', 'acme'))
        ->assertOk()
        ->assertJsonPath('runs.0.state', 'needs_review')
        ->assertJsonPath('runs.0.packages', 'drupal/core')
        ->assertJsonPath('runs.0.needs_review_reason', 'Only fixed in 11.x, and other packages require the current major.')
        ->assertJsonPath('runs.0.advisories.0.advisory_id', 'SA-CORE-2026-004');

    $this->withToken($this->read)->getJson(route('api.pilot.security-findings.index', 'acme'))
        ->assertOk()
        ->assertJsonPath('findings.0.severity', 'critical');
});

test('a pull request Pilot opens waits for a person when the site starts previews by hand', function (): void {
    Queue::fake();
    $this->site->update(['preview_auto_start' => false]);

    pilotPullRequest($this)->assertOk()->assertJson(['previewed' => 0]);

    expect(Environment::where('site_id', $this->site->id)->where('type', 'preview')->exists())->toBeFalse()
        ->and(PreviewRequest::count())->toBe(0);
    Queue::assertNotPushed(CreateEnvironmentJob::class);
});

test('previews start by hand and wait for a deploy unless the site opts in', function (): void {
    $site = Site::factory()->create();

    expect($site->refresh()->preview_auto_start)->toBeFalse()
        ->and($site->preview_auto_deploy)->toBeFalse()
        ->and($site->preview_cleanup_on_close)->toBeTrue();
});

test('a pull request Pilot opens builds a preview on a site connected to Pilot', function (): void {
    Queue::fake();

    pilotPullRequest($this)->assertOk()->assertJson(['previewed' => 1]);

    $env = Environment::where('site_id', $this->site->id)->where('branch', 'pilot/12-fix-search')->firstOrFail();
    $preview = PreviewRequest::firstOrFail();

    expect($env->type)->toBe('preview')
        ->and($preview->public_id)->toStartWith('prv_')
        ->and($preview->pull_request_number)->toBe(12)
        ->and($preview->created_environment)->toBeTrue()
        ->and($preview->user_id)->toBe($this->user->id);
    Queue::assertPushed(CreateEnvironmentJob::class);

    $env->update(['status' => 'active', 'health_ok' => true]);
    $this->withToken($this->read)->getJson(route('api.pilot.previews.index', ['acme', 'pull_request' => 12]))
        ->assertOk()
        ->assertJsonCount(1, 'previews')
        ->assertJsonPath('previews.0.id', $preview->public_id)
        ->assertJsonPath('previews.0.status', 'ready')
        ->assertJsonPath('previews.0.url', $env->url)
        ->assertJsonPath('previews.0.pull_request', 12)
        ->assertJsonPath('previews.0.pull_request_commit_sha', str_repeat('b', 40))
        ->assertJsonPath('previews.0.stops_at', $env->created_at->copy()->addHour()->format(DATE_ATOM));
});

test('pull requests that people open do not build a preview', function (): void {
    Queue::fake();

    pilotPullRequest($this, ['pull_request' => ['user' => ['login' => 'chris']]])->assertOk()->assertJson(['previewed' => 0]);

    expect(Environment::where('branch', 'pilot/12-fix-search')->exists())->toBeFalse()
        ->and(PreviewRequest::count())->toBe(0);
    Queue::assertNotPushed(CreateEnvironmentJob::class);
});

test('a Pilot pull request builds no preview unless the site allowed Pilot previews', function (Closure $connect): void {
    Queue::fake();
    McpGrant::query()->delete();
    $connect($this);

    pilotPullRequest($this)->assertOk()->assertJson(['previewed' => 0]);

    expect(Environment::where('branch', 'pilot/12-fix-search')->exists())->toBeFalse();
})->with([
    'not connected' => [fn (): null => null],
    'read only' => [fn ($test): string => pilotToken($test->user, $test->client)],
    'another site ticked' => [fn ($test): string => pilotToken($test->user, $test->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_PREVIEWS], [pilotSite($test->user, ['slug' => 'second', 'git_remote_url' => 'https://github.com/acme/other.git'])->id])],
    'revoked' => [fn ($test) => tap(pilotToken($test->user, $test->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_PREVIEWS]), fn () => McpGrant::query()->update(['revoked_at' => now()]))],
]);

test('a Pilot pull request never builds a preview of the main branches or from a fork', function (array $overrides): void {
    Queue::fake();

    pilotPullRequest($this, $overrides)->assertOk();

    expect(PreviewRequest::count())->toBe(0);
    Queue::assertNotPushed(CreateEnvironmentJob::class);
})->with([
    'the default branch' => [['pull_request' => ['head' => ['ref' => 'main']]]],
    'the develop branch' => [['pull_request' => ['head' => ['ref' => 'develop']]]],
    'a fork' => [['pull_request' => ['head' => ['repo' => ['full_name' => 'evil/site']]]]],
]);

test('a site at its preview limit skips the Pilot preview', function (): void {
    Queue::fake();
    config()->set('lifna.max_preview_environments', 1);
    Environment::factory()->for($this->site)->create(['slug' => 'feature-a', 'name' => 'feature-a', 'type' => 'preview', 'branch' => 'feature-a']);

    pilotPullRequest($this)->assertOk()->assertJson(['previewed' => 0]);

    expect(PreviewRequest::count())->toBe(0);
});

test('reopening a Pilot pull request reuses its preview and starts it again', function (): void {
    Queue::fake();
    pilotPullRequest($this)->assertOk();
    $env = Environment::where('branch', 'pilot/12-fix-search')->firstOrFail();
    $env->update(['status' => 'paused']);

    pilotPullRequest($this, ['action' => 'reopened'])->assertOk()->assertJson(['previewed' => 1]);

    expect(PreviewRequest::count())->toBe(1)
        ->and(Environment::where('branch', 'pilot/12-fix-search')->count())->toBe(1)
        ->and($env->refresh()->status)->toBe('provisioning');
    Queue::assertPushed(StartPreviewEnvironmentJob::class, fn (StartPreviewEnvironmentJob $job): bool => $job->environmentId === $env->id);
});

test('Pilot can start its stopped preview again', function (): void {
    Queue::fake();
    pilotPullRequest($this)->assertOk();
    $preview = PreviewRequest::firstOrFail();
    $env = $preview->environment;
    $env->update(['status' => 'paused']);

    $this->withToken($this->read)->postJson(route('api.pilot.previews.start', $preview->public_id))
        ->assertForbidden()
        ->assertJson(['error' => 'insufficient_scope']);
    expect($env->refresh()->status)->toBe('paused');

    $this->withToken($this->previews)->postJson(route('api.pilot.previews.start', $preview->public_id))
        ->assertStatus(202)
        ->assertJsonPath('preview.status', 'building');

    expect($env->refresh()->status)->toBe('provisioning')
        ->and(McpToolCall::where('tool', 'pilot_api.start_preview')->where('outcome', 'ok')->where('environment_id', $env->id)->exists())->toBeTrue();
    Queue::assertPushed(StartPreviewEnvironmentJob::class, fn (StartPreviewEnvironmentJob $job): bool => $job->environmentId === $env->id);
});

test('a preview removed with its pull request cannot be started again', function (): void {
    Queue::fake();
    pilotPullRequest($this)->assertOk();
    $preview = PreviewRequest::firstOrFail();
    $preview->environment->delete();

    $this->withToken($this->previews)->postJson(route('api.pilot.previews.start', $preview->public_id))
        ->assertStatus(409)
        ->assertJson(['error' => 'preview_removed']);
});

test('Pilot cannot read or start previews on another customer\'s site', function (): void {
    Queue::fake();
    $other = User::factory()->create(['account_type' => 'customer']);
    $otherSite = pilotSite($other, ['slug' => 'someone-else']);
    $otherEnv = Environment::factory()->for($otherSite)->create(['slug' => 'pilot-9', 'name' => 'pilot/9', 'type' => 'preview', 'branch' => 'pilot/9', 'status' => 'paused']);
    $theirs = PreviewRequest::create(['site_id' => $otherSite->id, 'environment_id' => $otherEnv->id, 'user_id' => $other->id, 'branch' => 'pilot/9', 'created_environment' => true]);

    $this->withToken($this->previews)->getJson(route('api.pilot.previews.index', 'someone-else'))->assertNotFound();
    $this->withToken($this->previews)->getJson(route('api.pilot.previews.show', $theirs->public_id))->assertNotFound();
    $this->withToken($this->previews)->postJson(route('api.pilot.previews.start', $theirs->public_id))->assertNotFound();

    expect($otherEnv->refresh()->status)->toBe('paused');
    Queue::assertNothingPushed();
});

test('Pilot can read an environment\'s performance', function (): void {
    config()->set('lifna.performance.enabled', true);

    $this->withToken($this->read)->getJson(route('api.pilot.environments.performance', ['acme', 'main', 'hours' => 72]))
        ->assertOk()
        ->assertJsonPath('performance.hours', 72)
        ->assertJsonPath('performance.requests', 0)
        ->assertJsonCount(72, 'performance.series');

    config()->set('lifna.performance.enabled', false);
    $this->withToken($this->read)->getJson(route('api.pilot.environments.performance', ['acme', 'main']))->assertNotFound();
});

test('the consent screen offers previews of Pilot\'s pull requests', function (): void {
    $verifier = Str::random(64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $this->actingAs($this->user)
        ->get(route('mcp.oauth.authorize', [
            'client_id' => $this->client->client_id,
            'redirect_uri' => PILOT_REDIRECT,
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:read mcp:previews',
        ]))
        ->assertOk()
        ->assertSee('Preview its pull requests')
        ->assertSee('value="mcp:previews" checked', false);

    expect(McpGrant::latest('id')->first()->scopeLabel())->toBe('read, preview its pull requests');
});

test('a failed deploy offers Fix with Pilot when Pilot is set up', function (): void {
    $prod = $this->site->environments()->where('slug', 'main')->first();
    $failed = Deployment::create(['site_id' => $this->site->id, 'environment_id' => $prod->id, 'branch' => 'main', 'status' => 'failed', 'trigger' => 'manual', 'log' => 'boom']);
    $ok = Deployment::create(['site_id' => $this->site->id, 'environment_id' => $prod->id, 'branch' => 'main', 'status' => 'success', 'trigger' => 'manual', 'log' => 'ok']);

    config()->set('lifna.pilot.url', '');
    $this->actingAs($this->user)->get(route('deployments.show', ['acme', $failed->id]))->assertOk()->assertDontSee('Fix with Pilot');

    config()->set('lifna.pilot.url', 'https://pilot.example');
    $this->actingAs($this->user)->get(route('deployments.show', ['acme', $failed->id]))
        ->assertOk()
        ->assertSee('Fix with Pilot')
        ->assertSee('https://pilot.example/integrations/lifna-core/start?intent=fix_deploy', false)
        ->assertSee('deployment=' . $failed->id, false);
    $this->actingAs($this->user)->get(route('deployments.show', ['acme', $ok->id]))->assertOk()->assertDontSee('Fix with Pilot');
});

test('the Performance and Drupal logs pages offer Analyse with Pilot', function (): void {
    config()->set('lifna.pilot.url', 'https://pilot.example');
    config()->set('lifna.performance.enabled', true);

    $this->actingAs($this->user)->get(route('sites.radar', ['acme', 'env' => 'main', 'view' => 'performance']))
        ->assertOk()
        ->assertSee('Analyse with Pilot')
        ->assertSee('intent=analyse_performance', false);

    $link = app(App\Services\PilotApi\PilotLinks::class)->analyseLogs($this->site->environments()->where('slug', 'main')->first());
    expect($link)->toContain('intent=analyse_logs')->toContain('site=acme')->toContain('environment=main');
});

test('the whole Pilot preview journey: opened, built, stopped, started, pushed, closed and removed', function (): void {
    Queue::fake();
    $github = Mockery::mock(App\Services\GitHubService::class)->makePartial();
    $github->shouldReceive('pullRequestsForBranch')->andReturn([['number' => 12, 'state' => 'closed', 'merged_at' => null, 'closed_at' => now()->toIso8601String()]]);
    app()->instance(App\Services\GitHubService::class, $github);

    // 1. Pilot opens a pull request: Lifna builds its preview.
    pilotPullRequest($this)->assertOk()->assertJson(['previewed' => 1]);
    $preview = PreviewRequest::firstOrFail();
    $env = $preview->environment;
    $env->update(['status' => 'active', 'health_ok' => true, 'started_at' => now()->subHours(2)]);
    $this->withToken($this->read)->getJson(route('api.pilot.previews.show', $preview->public_id))->assertJsonPath('preview.status', 'ready');

    // 2. The site's "Stop previews after" setting stops it.
    $this->artisan('lifna:stop-expired-previews')->assertSuccessful();
    expect($env->refresh()->status)->toBe('paused');
    $this->withToken($this->read)->getJson(route('api.pilot.previews.show', $preview->public_id))->assertJsonPath('preview.status', 'stopped');

    // 3. A push while stopped is not deployed; Pilot starts it, which catches up with the branch.
    $push = ['ref' => 'refs/heads/pilot/12-fix-search', 'after' => str_repeat('c', 40), 'repository' => ['full_name' => 'acme/site'], 'head_commit' => ['message' => 'Tidy']];
    $this->postJson(route('api.github.webhook'), $push, ['X-GitHub-Event' => 'push', 'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($push), 'test-github-secret')])->assertOk();
    expect(Deployment::where('environment_id', $env->id)->exists())->toBeFalse();
    $this->withToken($this->previews)->postJson(route('api.pilot.previews.start', $preview->public_id))->assertStatus(202);
    $action = App\Models\Action::where('environment_id', $env->id)->where('type', 'restart')->latest('id')->firstOrFail();
    (new StartPreviewEnvironmentJob($env->id, $action->id))->handle(app(App\Services\SiteProvisioningService::class), app(App\Services\TraefikRouter::class));
    expect($env->refresh()->status)->toBe('active');
    Queue::assertPushed(App\Jobs\DeployEnvironmentJob::class);

    // 4. Pilot's pull request is closed without merging: its preview is removed and reported as removed.
    $closed = ['action' => 'closed', 'number' => 12, 'repository' => ['full_name' => 'acme/site'], 'pull_request' => [
        'merged' => false, 'merged_at' => null, 'closed_at' => now()->toIso8601String(),
        'head' => ['ref' => 'pilot/12-fix-search', 'repo' => ['full_name' => 'acme/site']],
    ]];
    $this->postJson(route('api.github.webhook'), $closed, ['X-GitHub-Event' => 'pull_request', 'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($closed), 'test-github-secret')])
        ->assertJson(['queued' => 1]);
    (new App\Jobs\DeletePreviewEnvironmentJob($env->id, 12, false))->handle(app(App\Services\PreviewEnvironmentCleanupService::class), $github);

    expect($env->refresh()->trashed())->toBeTrue()
        ->and($preview->refresh()->removed_at)->not->toBeNull();
    $this->withToken($this->read)->getJson(route('api.pilot.previews.show', $preview->public_id))->assertJsonPath('preview.status', 'removed');
    $this->withToken($this->previews)->postJson(route('api.pilot.previews.start', $preview->public_id))->assertStatus(409);
});
