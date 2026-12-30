<?php

use App\Jobs\DeletePreviewEnvironmentJob;
use App\Jobs\RemoveMergedPreviewsJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PreviewRequest;
use App\Models\Site;
use App\Services\GitHubService;
use App\Services\PreviewEnvironmentCleanupService;
use Illuminate\Support\Facades\Queue;

function mergedPullRequestPayload(string $branch = 'feature-search', array $overrides = []): array
{
    return array_replace_recursive([
        'action' => 'closed',
        'number' => 42,
        'repository' => ['full_name' => 'acme/settle-railway'],
        'pull_request' => [
            'merged' => true,
            'merged_at' => now()->toIso8601String(),
            'head' => ['ref' => $branch, 'repo' => ['full_name' => 'acme/settle-railway']],
        ],
    ], $overrides);
}

function pullRequestWebhookHeaders(array $payload): array
{
    return [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'test-github-secret'),
    ];
}

function previewSite(): Site
{
    return Site::factory()->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
        'preview_env_count' => 1,
    ]);
}

function previewEnvironment(Site $site, string $branch = 'feature-search', array $attributes = []): Environment
{
    return Environment::factory()->for($site)->create(array_merge([
        'name' => $branch,
        'slug' => $branch,
        'type' => 'preview',
        'branch' => $branch,
    ], $attributes));
}

/** GitHub's answer for the branch's pull requests when the delete job asks again. */
function githubPulls(array|Throwable $pulls = [['number' => 42, 'state' => 'closed', 'merged_at' => '2026-12-21T10:00:00Z']]): GitHubService
{
    $github = Mockery::mock(GitHubService::class);
    $expectation = $github->shouldReceive('pullRequestsForBranch');
    $pulls instanceof Throwable ? $expectation->andThrow($pulls) : $expectation->andReturn($pulls);

    return $github;
}

beforeEach(function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
});

test('merging a pull request queues deletion of its branch test environment', function (): void {
    Queue::fake();
    $site = previewSite();
    $env = previewEnvironment($site);
    $other = previewEnvironment($site, 'feature-other');
    $payload = mergedPullRequestPayload();

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ok' => true, 'queued' => 1]);

    Queue::assertPushedOn('provisioning', DeletePreviewEnvironmentJob::class, fn (DeletePreviewEnvironmentJob $job): bool => $job->environmentId === $env->id && $job->pullRequestNumber === 42);
    Queue::assertNotPushed(DeletePreviewEnvironmentJob::class, fn (DeletePreviewEnvironmentJob $job): bool => $job->environmentId === $other->id);
});

test('the delete job removes the test environment and records why', function (): void {
    $site = previewSite();
    $env = previewEnvironment($site);

    (new DeletePreviewEnvironmentJob($env->id, 42))->handle(app(PreviewEnvironmentCleanupService::class), githubPulls());

    $action = Action::where('environment_id', $env->id)->where('type', 'environment_delete')->first();

    expect($env->refresh()->trashed())->toBeTrue()
        ->and($site->refresh()->preview_env_count)->toBe(0)
        ->and($action->status)->toBe('success')
        ->and($action->type_label)->toBe('Delete environment')
        ->and($action->message)->toBe('Test environment feature-search deleted after pull request #42 was merged.')
        ->and($action->metadata['pull_request_number'])->toBe(42);
});

test('the delete job waits while the test environment is deploying', function (): void {
    $site = previewSite();
    $env = previewEnvironment($site, attributes: ['status' => 'deploying']);

    expect(app(PreviewEnvironmentCleanupService::class)->remove($env, 42))->toBeFalse()
        ->and($env->refresh()->trashed())->toBeFalse();
});

test('closing a pull request without merging removes the preview Lifna built for it', function (): void {
    Queue::fake();
    $site = previewSite();
    $env = previewEnvironment($site);
    PreviewRequest::create(['site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'feature-search', 'pull_request_number' => 42, 'created_environment' => true]);
    $payload = mergedPullRequestPayload(overrides: ['pull_request' => ['merged' => false, 'merged_at' => null, 'closed_at' => now()->toIso8601String()]]);

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['queued' => 1]);

    Queue::assertPushed(DeletePreviewEnvironmentJob::class, fn (DeletePreviewEnvironmentJob $job): bool => $job->environmentId === $env->id && ! $job->merged);
});

test('closing a pull request without merging leaves a preview someone made by hand', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site);
    $payload = mergedPullRequestPayload(overrides: ['pull_request' => ['merged' => false, 'merged_at' => null, 'closed_at' => now()->toIso8601String()]]);

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['queued' => 0]);

    Queue::assertNothingPushed();
});

test('closing one pull request leaves a preview another pull request built on the same branch', function (): void {
    Queue::fake();
    $site = previewSite();
    $env = previewEnvironment($site);
    PreviewRequest::create(['site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'feature-search', 'pull_request_number' => 43, 'created_environment' => true]);
    $payload = mergedPullRequestPayload(overrides: ['pull_request' => ['merged' => false, 'merged_at' => null, 'closed_at' => now()->toIso8601String()]]);

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))->assertJson(['queued' => 0]);
});

test('the delete job keeps the preview while another pull request for the branch is open', function (): void {
    $site = previewSite();
    $env = previewEnvironment($site);

    (new DeletePreviewEnvironmentJob($env->id, 42))->handle(app(PreviewEnvironmentCleanupService::class), githubPulls([
        ['number' => 42, 'state' => 'closed', 'merged_at' => '2026-12-21T10:00:00Z'],
        ['number' => 51, 'state' => 'open', 'merged_at' => null],
    ]));

    expect($env->refresh()->trashed())->toBeFalse()
        ->and($env->status)->not->toBe('deleting');
});

test('the delete job removes nothing when GitHub cannot be asked', function (): void {
    Queue::fake();
    $site = previewSite();
    $env = previewEnvironment($site);

    $job = (new DeletePreviewEnvironmentJob($env->id, 42))->withFakeQueueInteractions();
    $job->handle(app(PreviewEnvironmentCleanupService::class), githubPulls(new RuntimeException('GitHub is down')));

    $job->assertReleased(300);
    expect($env->refresh()->trashed())->toBeFalse();
});

test('removing a preview marks its Pilot record removed', function (): void {
    $site = previewSite();
    $env = previewEnvironment($site);
    $request = PreviewRequest::create(['site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'feature-search', 'pull_request_number' => 42, 'created_environment' => true]);

    app(PreviewEnvironmentCleanupService::class)->remove($env, 42, false);

    expect($request->fresh()->removed_at)->not->toBeNull();
});

test('a preview being stopped is not removed until the stop finishes', function (): void {
    $site = previewSite();
    $env = previewEnvironment($site, attributes: ['status' => 'pausing']);

    expect(app(PreviewEnvironmentCleanupService::class)->remove($env, 42))->toBeFalse();
});

test('the delete job says when a pull request was closed without merging', function (): void {
    $site = previewSite();
    $env = previewEnvironment($site);

    (new DeletePreviewEnvironmentJob($env->id, 42, false))->handle(app(PreviewEnvironmentCleanupService::class), githubPulls());

    expect($env->refresh()->trashed())->toBeTrue()
        ->and(Action::where('environment_id', $env->id)->where('type', 'environment_delete')->value('message'))
        ->toBe('Test environment feature-search deleted after pull request #42 was closed.');
});

test('reopening or editing a pull request leaves the test environment alone', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site);
    $payload = mergedPullRequestPayload(overrides: ['action' => 'edited', 'pull_request' => ['merged' => false, 'merged_at' => null]]);

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ignored' => true]);

    Queue::assertNothingPushed();
});

test('a merged pull request from a fork never deletes a same-named branch environment', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site);
    $payload = mergedPullRequestPayload(overrides: ['pull_request' => ['head' => ['repo' => ['full_name' => 'someone/settle-railway']]]]);

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ignored' => true]);

    Queue::assertNothingPushed();
});

test('merging from a long-lived branch keeps environments on it', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site, 'develop');
    Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production', 'branch' => 'main']);
    $payload = mergedPullRequestPayload('develop');

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['queued' => 0]);

    Queue::assertNothingPushed();
});

test('a test environment created after the merge is kept', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site);
    $payload = mergedPullRequestPayload(overrides: ['pull_request' => ['merged_at' => now()->subDay()->toIso8601String()]]);

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['queued' => 0]);

    Queue::assertNothingPushed();
});

test('a merged pull request for another repository is ignored', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site);
    $payload = mergedPullRequestPayload(overrides: [
        'repository' => ['full_name' => 'other/repo'],
        'pull_request' => ['head' => ['repo' => ['full_name' => 'other/repo']]],
    ]);

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['queued' => 0]);

    Queue::assertNothingPushed();
});

test('pull request webhooks need a valid signature', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site);
    $payload = mergedPullRequestPayload();

    $this->postJson(route('api.github.webhook'), $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'wrong-secret'),
    ])->assertStatus(401);

    Queue::assertNothingPushed();
});

test('the sweep deletes test environments whose merge webhook was missed', function (): void {
    Queue::fake();
    $site = previewSite();
    $merged = previewEnvironment($site, 'feature-merged', ['created_at' => now()->subDays(2)]);
    $open = previewEnvironment($site, 'feature-open', ['created_at' => now()->subDays(2)]);
    $reused = previewEnvironment($site, 'feature-reused', ['created_at' => now()->subHour()]);

    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('pullRequestsForBranch')->andReturnUsing(fn (Site $site, string $branch): array => match ($branch) {
        'feature-merged' => [['number' => 7, 'state' => 'closed', 'merged_at' => now()->subDay()->toIso8601String()]],
        'feature-open' => [
            ['number' => 9, 'state' => 'open', 'merged_at' => null],
            ['number' => 8, 'state' => 'closed', 'merged_at' => now()->subDay()->toIso8601String()],
        ],
        'feature-reused' => [['number' => 3, 'state' => 'closed', 'merged_at' => now()->subDays(30)->toIso8601String()]],
        'feature-abandoned' => [['number' => 11, 'state' => 'closed', 'merged_at' => null, 'closed_at' => now()->subHours(2)->toIso8601String()]],
        default => [],
    });
    app()->instance(GitHubService::class, $github);
    $abandoned = previewEnvironment($site, 'feature-abandoned', ['created_at' => now()->subDays(2)]);

    $this->artisan('lifna:cleanup-merged-previews')
        ->expectsOutput('Queued deletion of 2 test environment(s).')
        ->assertSuccessful();

    Queue::assertPushed(DeletePreviewEnvironmentJob::class, 2);
    Queue::assertPushed(DeletePreviewEnvironmentJob::class, fn (DeletePreviewEnvironmentJob $job): bool => $job->environmentId === $abandoned->id && $job->pullRequestNumber === 11 && ! $job->merged);
    Queue::assertPushed(DeletePreviewEnvironmentJob::class, fn (DeletePreviewEnvironmentJob $job): bool => $job->environmentId === $merged->id && $job->pullRequestNumber === 7);
    expect($open->refresh()->trashed())->toBeFalse()
        ->and($reused->refresh()->trashed())->toBeFalse();
});

test('the sweep dry run deletes nothing', function (): void {
    Queue::fake();
    $site = previewSite();
    $env = previewEnvironment($site, 'feature-merged', ['created_at' => now()->subDays(2)]);

    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('pullRequestsForBranch')->andReturn([['number' => 7, 'state' => 'closed', 'merged_at' => now()->subDay()->toIso8601String()]]);
    app()->instance(GitHubService::class, $github);

    $this->artisan('lifna:cleanup-merged-previews --dry-run')
        ->expectsOutput("{$site->slug}/{$env->slug}: would delete (pull request #7 merged)")
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

test('pull requests for a branch are read from the site repository', function (): void {
    $site = previewSite();
    $site->forceFill(['git_token' => Illuminate\Support\Facades\Crypt::encryptString('gho_site_token')])->save();
    Illuminate\Support\Facades\Http::fake([
        'https://api.github.com/repos/acme/settle-railway/pulls*' => Illuminate\Support\Facades\Http::response([
            ['number' => 5, 'state' => 'closed', 'merged_at' => '2026-12-01T10:00:00Z', 'head' => ['ref' => 'feature-search']],
            ['number' => 6, 'state' => 'open', 'merged_at' => null, 'head' => ['ref' => 'other']],
        ]),
    ]);

    expect(app(GitHubService::class)->pullRequestsForBranch($site, 'feature-search'))
        ->toBe([['number' => 5, 'state' => 'closed', 'merged_at' => '2026-12-01T10:00:00Z', 'closed_at' => null, 'head_sha' => null]]);

    Illuminate\Support\Facades\Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), 'head=acme%3Afeature-search')
        && str_contains((string) $request->url(), 'state=all'));
});

test('an existing push-only repository webhook gains pull request events', function (): void {
    $site = previewSite();
    $site->forceFill(['git_token' => Illuminate\Support\Facades\Crypt::encryptString('gho_site_token')])->save();
    Illuminate\Support\Facades\Http::fake([
        'https://api.github.com/repos/acme/settle-railway/hooks?per_page=100' => Illuminate\Support\Facades\Http::response([
            ['id' => 55, 'name' => 'web', 'events' => ['push'], 'config' => ['url' => route('api.github.webhook')]],
        ]),
        'https://api.github.com/repos/acme/settle-railway/hooks/55' => Illuminate\Support\Facades\Http::response(['id' => 55]),
    ]);

    expect(app(GitHubService::class)->ensurePushWebhookForSite($site))->toBeTrue();

    Illuminate\Support\Facades\Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && $request->url() === 'https://api.github.com/repos/acme/settle-railway/hooks/55'
        && $request['add_events'] === ['pull_request']);
});

test('a site that keeps previews after their pull request closes is left alone by the webhook and the sweep', function (): void {
    Queue::fake();
    $site = previewSite();
    $site->update(['preview_cleanup_on_close' => false]);
    previewEnvironment($site);
    $payload = mergedPullRequestPayload();

    $this->postJson(route('api.github.webhook'), $payload, pullRequestWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ok' => true, 'queued' => 0]);
    app()->instance(GitHubService::class, githubPulls());
    $this->artisan('lifna:cleanup-merged-previews')->assertSuccessful();

    Queue::assertNotPushed(DeletePreviewEnvironmentJob::class);
});

function pushToSiteRepository(string $branch, array $overrides = []): Illuminate\Testing\TestResponse
{
    $payload = array_replace([
        'ref' => 'refs/heads/' . $branch,
        'after' => str_repeat('a', 40),
        'repository' => ['full_name' => 'acme/settle-railway'],
    ], $overrides);

    return test()->postJson(route('api.github.webhook'), $payload, [
        ...pullRequestWebhookHeaders($payload),
        'X-GitHub-Event' => 'push',
    ]);
}

test('a push to the default branch checks for previews whose pull request was merged', function (): void {
    Queue::fake();
    $site = previewSite();
    previewEnvironment($site);

    pushToSiteRepository($site->git_default_branch ?: 'main')->assertOk();

    Queue::assertPushedOn('provisioning', RemoveMergedPreviewsJob::class, fn (RemoveMergedPreviewsJob $job): bool => $job->siteId === $site->id);
});

test('deleting a branch checks for merged previews and deploys nothing', function (): void {
    Queue::fake();
    previewEnvironment(previewSite());

    pushToSiteRepository('feature-search', ['after' => str_repeat('0', 40), 'deleted' => true])
        ->assertOk()
        ->assertJson(['ignored' => true]);

    Queue::assertPushed(RemoveMergedPreviewsJob::class, 1);
    Queue::assertNotPushed(App\Jobs\DeployEnvironmentJob::class);
});

test('a push to a feature branch or a site without previews checks nothing', function (): void {
    Queue::fake();
    $site = previewSite();

    pushToSiteRepository($site->git_default_branch ?: 'main')->assertOk();
    previewEnvironment($site);
    pushToSiteRepository('feature-search')->assertOk();

    Queue::assertNotPushed(RemoveMergedPreviewsJob::class);
});

test('the check after a push deletes only previews whose pull request was merged', function (): void {
    Queue::fake();
    $site = previewSite();
    $merged = previewEnvironment($site, 'feature-merged', ['created_at' => now()->subDay()]);
    previewEnvironment($site, 'feature-open', ['created_at' => now()->subDay()]);
    $otherSite = previewSite();
    previewEnvironment($otherSite, 'feature-merged', ['created_at' => now()->subDay()]);

    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('pullRequestsForBranch')->twice()->andReturnUsing(fn (Site $site, string $branch): array => $branch === 'feature-merged'
        ? [['number' => 7, 'state' => 'closed', 'merged_at' => now()->toIso8601String()]]
        : [['number' => 8, 'state' => 'open', 'merged_at' => null]]);
    app()->instance(GitHubService::class, $github);

    (new RemoveMergedPreviewsJob($site->id))->handle(app(PreviewEnvironmentCleanupService::class));

    Queue::assertPushed(DeletePreviewEnvironmentJob::class, 1);
    Queue::assertPushed(DeletePreviewEnvironmentJob::class, fn (DeletePreviewEnvironmentJob $job): bool => $job->environmentId === $merged->id && $job->pullRequestNumber === 7);
});
