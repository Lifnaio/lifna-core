<?php

use App\Enums\PilotTaskState;
use App\Jobs\CreateEnvironmentJob;
use App\Jobs\RemovePilotPreviewJob;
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
    ], $attributes));
    Environment::factory()->for($site)->create(['slug' => 'main', 'name' => 'Production', 'type' => 'production', 'branch' => 'main', 'deploy_mode' => 'manual']);

    return $site;
}

beforeEach(function (): void {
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

test('requesting a preview needs the previews permission', function (): void {
    Queue::fake();

    $this->withToken($this->read)->postJson(route('api.pilot.previews.store'), ['site' => 'acme', 'branch' => 'pilot/12-fix-search'])
        ->assertForbidden()
        ->assertJson(['error' => 'insufficient_scope']);

    expect(Environment::where('branch', 'pilot/12-fix-search')->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

test('Pilot can request a preview of its branch and read its status', function (): void {
    Queue::fake();

    $response = $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), [
        'site' => 'acme',
        'branch' => 'pilot/12-fix-search',
        'commit_sha' => str_repeat('b', 40),
        'repository' => 'Acme/Site',
        'task_id' => 'tsk_123',
    ])->assertStatus(202)->assertJsonPath('preview.status', 'building');

    $env = Environment::where('site_id', $this->site->id)->where('branch', 'pilot/12-fix-search')->firstOrFail();
    $preview = PreviewRequest::firstOrFail();

    expect($response->json('preview_id'))->toBe($preview->public_id)->toStartWith('prv_')
        ->and($env->type)->toBe('preview')
        ->and($preview->created_environment)->toBeTrue()
        ->and($preview->external_ref)->toBe('tsk_123');
    Queue::assertPushed(CreateEnvironmentJob::class);

    $env->update(['status' => 'active', 'health_ok' => true]);
    $this->withToken($this->read)->getJson(route('api.pilot.previews.show', $preview->public_id))
        ->assertOk()
        ->assertJsonPath('preview.status', 'ready')
        ->assertJsonPath('preview.url', $env->url)
        ->assertJsonPath('preview.requested_commit_sha', str_repeat('b', 40))
        ->assertJsonPath('preview.stops_at', $env->created_at->copy()->addHour()->format(DATE_ATOM));

    expect(McpToolCall::where('tool', 'pilot_api.request_preview')->where('outcome', 'ok')->where('environment_id', $env->id)->exists())->toBeTrue();
});

test('asking again for the same branch reuses the preview and starts it if it stopped', function (): void {
    Queue::fake();
    $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'acme', 'branch' => 'pilot/12-fix-search', 'task_id' => 'tsk_123'])->assertStatus(202);
    $env = Environment::where('branch', 'pilot/12-fix-search')->firstOrFail();
    $env->update(['status' => 'paused']);

    $id = $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'acme', 'branch' => 'pilot/12-fix-search', 'task_id' => 'tsk_123'])
        ->assertStatus(202)
        ->json('preview_id');

    expect(PreviewRequest::count())->toBe(1)
        ->and(PreviewRequest::first()->public_id)->toBe($id)
        ->and(Environment::where('branch', 'pilot/12-fix-search')->count())->toBe(1)
        ->and($env->refresh()->status)->toBe('provisioning');
    Queue::assertPushed(StartPreviewEnvironmentJob::class, fn (StartPreviewEnvironmentJob $job): bool => $job->environmentId === $env->id);
});

test('a site at its preview limit answers preview_limit_reached', function (): void {
    Queue::fake();
    config()->set('lifna.max_preview_environments', 1);
    Environment::factory()->for($this->site)->create(['slug' => 'feature-a', 'name' => 'feature-a', 'type' => 'preview', 'branch' => 'feature-a']);

    $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'acme', 'branch' => 'pilot/12-fix-search'])
        ->assertStatus(409)
        ->assertJson(['error' => 'preview_limit_reached', 'limit' => 1, 'in_use' => 1]);

    expect(PreviewRequest::count())->toBe(0);
});

test('previews are refused for sites, repositories and branches they do not fit', function (array $site, array $body, string $error): void {
    Queue::fake();
    $this->site->update($site);

    $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'acme'] + $body)
        ->assertStatus(422)
        ->assertJson(['error' => $error]);
})->with([
    'code kept in Lifna' => [['type' => 'new', 'git_provider' => null], ['branch' => 'pilot/1'], 'unsupported_repository'],
    'another repository' => [[], ['branch' => 'pilot/1', 'repository' => 'evil/site'], 'repository_mismatch'],
    'the default branch' => [[], ['branch' => 'main'], 'branch_not_allowed'],
    'the develop branch' => [[], ['branch' => 'develop'], 'branch_not_allowed'],
    'a path-like branch' => [[], ['branch' => 'pilot/../main'], 'invalid_request'],
]);

test('Pilot cannot request, read or remove previews on another customer\'s site', function (): void {
    Queue::fake();
    $other = User::factory()->create(['account_type' => 'customer']);
    $otherSite = pilotSite($other, ['slug' => 'someone-else']);
    $otherEnv = Environment::factory()->for($otherSite)->create(['slug' => 'pilot-9', 'name' => 'pilot/9', 'type' => 'preview', 'branch' => 'pilot/9']);
    $theirs = PreviewRequest::create(['site_id' => $otherSite->id, 'environment_id' => $otherEnv->id, 'user_id' => $other->id, 'branch' => 'pilot/9', 'created_environment' => true]);

    $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'someone-else', 'branch' => 'pilot/1'])->assertNotFound();
    $this->withToken($this->previews)->getJson(route('api.pilot.previews.show', $theirs->public_id))->assertNotFound();
    $this->withToken($this->previews)->deleteJson(route('api.pilot.previews.destroy', $theirs->public_id))->assertNotFound();

    expect($theirs->refresh()->removed_at)->toBeNull();
    Queue::assertNothingPushed();
});

test('removing a preview Pilot started deletes its environment', function (): void {
    Queue::fake();
    $id = $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'acme', 'branch' => 'pilot/12-fix-search'])->json('preview_id');
    $env = Environment::where('branch', 'pilot/12-fix-search')->firstOrFail();
    $env->update(['status' => 'active']);

    $this->withToken($this->previews)->deleteJson(route('api.pilot.previews.destroy', $id))
        ->assertStatus(202)
        ->assertJsonPath('preview.status', 'removed');

    Queue::assertPushed(RemovePilotPreviewJob::class, fn (RemovePilotPreviewJob $job): bool => $job->environmentId === $env->id);

    (new RemovePilotPreviewJob($env->id, $this->user->id))->handle(app(App\Services\EnvironmentService::class), app(App\Services\ActionRecorder::class));
    expect($env->refresh()->trashed())->toBeTrue()
        ->and(App\Models\Action::where('environment_id', $env->id)->where('type', 'environment_delete')->value('message'))
        ->toBe('Preview pilot/12-fix-search deleted at Lifna Pilot\'s request.');
});

test('removing a request never deletes a preview someone made in the dashboard', function (): void {
    Queue::fake();
    $env = Environment::factory()->for($this->site)->create(['slug' => 'feature-a', 'name' => 'feature-a', 'type' => 'preview', 'branch' => 'feature-a', 'status' => 'active']);
    $id = $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'acme', 'branch' => 'feature-a'])->assertStatus(202)->json('preview_id');

    $this->withToken($this->previews)->deleteJson(route('api.pilot.previews.destroy', $id))->assertStatus(202);

    expect(PreviewRequest::first()->created_environment)->toBeFalse()
        ->and($env->refresh()->trashed())->toBeFalse();
    Queue::assertNotPushed(RemovePilotPreviewJob::class);
});

test('a read-only grant cannot remove previews', function (): void {
    Queue::fake();
    $id = $this->withToken($this->previews)->postJson(route('api.pilot.previews.store'), ['site' => 'acme', 'branch' => 'pilot/12'])->json('preview_id');

    $this->withToken($this->read)->deleteJson(route('api.pilot.previews.destroy', $id))->assertForbidden();

    expect(PreviewRequest::first()->removed_at)->toBeNull();
});

test('the consent screen offers the previews permission', function (): void {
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
        ->assertSee('Start and remove previews')
        ->assertSee('value="mcp:previews" checked', false);

    expect(McpGrant::latest('id')->first()->scopeLabel())->toBe('read, start and remove previews');
});
