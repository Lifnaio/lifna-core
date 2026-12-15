<?php

use App\Jobs\ReportPreviewStatusJob;
use App\Models\Environment;
use App\Models\Site;
use App\Services\PreviewStatusReporter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

const PREVIEW_SHA = 'fe02819aa1b2c3d4e5f60718293a4b5c6d7e8f90';

function previewStatusApp(): void
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $path = storage_path('framework/testing/github-app-' . Str::random(8) . '.pem');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $pem);

    config()->set('lifna.github.app_id', '123456');
    config()->set('lifna.github.app_private_key_path', $path);
}

function previewStatusSite(): Site
{
    return Site::factory()->create([
        'slug' => 'settle',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle.git',
        'github_installation_id' => 42,
    ]);
}

function previewStatusEnvironment(Site $site, array $attributes = []): Environment
{
    return Environment::factory()->for($site)->create(array_merge([
        'name' => 'feature-search',
        'slug' => 'feature-search',
        'type' => 'preview',
        'branch' => 'feature-search',
        'url' => 'https://feature-search.settle.lifna.site',
        'status' => 'active',
    ], $attributes));
}

/**
 * Fakes GitHub for one repository: the App grants pull_requests, grants
 * statuses only when $statuses is true, and lists the given PRs and comments.
 */
function fakePreviewGitHub(array $pulls, array $comments = [], bool $statuses = true): void
{
    Http::fake(function (Request $request) use ($pulls, $comments, $statuses) {
        $url = $request->url();

        if (str_ends_with($url, '/app/installations/42/access_tokens')) {
            $permissions = $request->data()['permissions'] ?? [];
            if (isset($permissions['statuses']) && ! $statuses) {
                return Http::response(['message' => 'The permissions requested are not granted to this installation.'], 422);
            }

            return Http::response(['token' => isset($permissions['statuses']) ? 'ghs_status' : 'ghs_comment'], 201);
        }

        if (str_starts_with($url, 'https://api.github.com/repos/acme/settle/pulls')) {
            return Http::response($pulls);
        }

        if (str_starts_with($url, 'https://api.github.com/repos/acme/settle/issues/7/comments') && $request->method() === 'GET') {
            return Http::response($comments);
        }

        return Http::response(['id' => 1], 201);
    });
}

function openPull(int $number = 7, string $state = 'open'): array
{
    return ['number' => $number, 'state' => $state, 'merged_at' => null, 'head' => ['ref' => 'feature-search', 'sha' => PREVIEW_SHA]];
}

beforeEach(function (): void {
    previewStatusApp();
    config()->set('app.url', 'https://app.lifna.io');
});

test('a successful deploy comments on the open pull request and sets a Lifna commit status', function (): void {
    fakePreviewGitHub([openPull()]);
    $site = previewStatusSite();
    $env = previewStatusEnvironment($site);
    $deployment = $site->deployments()->create([
        'branch' => 'feature-search',
        'trigger' => 'auto',
        'environment_id' => $env->id,
        'commit_hash' => PREVIEW_SHA,
        'status' => 'success',
        'started_at' => '2026-12-15 18:57:00',
        'finished_at' => '2026-12-15 18:59:00',
    ]);

    app(PreviewStatusReporter::class)->report($env);

    Http::assertSent(function (Request $request) use ($env, $deployment): bool {
        $body = (string) ($request->data()['body'] ?? '');

        return $request->method() === 'POST'
            && $request->url() === 'https://api.github.com/repos/acme/settle/issues/7/comments'
            && $request->header('Authorization')[0] === 'Bearer ghs_comment'
            && str_contains($body, '<!-- lifna-preview:' . $env->id . ' -->')
            && str_contains($body, '✅ **Deployment successful**')
            && str_contains($body, 'The latest deployment `fe02819` finished at Dec 15, 2026 6:59 PM UTC.')
            && str_contains($body, '[Visit test site](https://feature-search.settle.lifna.site)')
            && str_contains($body, '/sites/settle/deployments/' . $deployment->id)
            && str_contains($body, 'https://app.lifna.io/images/lifna-icon-512.png');
    });

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/acme/settle/statuses/' . PREVIEW_SHA
        && $request->header('Authorization')[0] === 'Bearer ghs_status'
        && $request->data() === [
            'state' => 'success',
            'description' => 'Test environment deployed',
            'target_url' => 'https://feature-search.settle.lifna.site',
            'context' => 'Lifna',
        ]);
});

test('later updates edit the existing Lifna comment instead of adding another', function (): void {
    $site = previewStatusSite();
    $env = previewStatusEnvironment($site, ['status' => 'deploying']);
    fakePreviewGitHub([openPull()], [
        ['id' => 501, 'user' => ['type' => 'User'], 'body' => 'Quoting <!-- lifna-preview:' . $env->id . ' -->'],
        ['id' => 502, 'user' => ['type' => 'Bot'], 'body' => "<!-- lifna-preview:{$env->id} -->\nold"],
    ]);

    app(PreviewStatusReporter::class)->report($env);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && $request->url() === 'https://api.github.com/repos/acme/settle/issues/comments/502'
        && str_contains((string) $request->data()['body'], '⏳ **Deploying**'));
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/issues/7/comments'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/statuses/') && $request->data()['state'] === 'pending');
});

test('a failed deploy reports failure on the deployed commit', function (): void {
    fakePreviewGitHub([openPull()]);
    $site = previewStatusSite();
    $env = previewStatusEnvironment($site, ['status' => 'failed']);
    $site->deployments()->create([
        'branch' => 'feature-search',
        'trigger' => 'auto',
        'environment_id' => $env->id,
        'commit_hash' => PREVIEW_SHA,
        'status' => 'failed',
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);

    app(PreviewStatusReporter::class)->report($env);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/7/comments')
        && $request->method() === 'POST'
        && str_contains((string) $request->data()['body'], '❌ **Deployment failed**'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/statuses/' . PREVIEW_SHA)
        && $request->data()['state'] === 'failure'
        && $request->data()['description'] === 'Deployment failed');
});

test('the comment is still posted when the app has not been granted commit statuses, and the refusal is remembered', function (): void {
    fakePreviewGitHub([openPull()], statuses: false);
    $env = previewStatusEnvironment(previewStatusSite());

    app(PreviewStatusReporter::class)->report($env);
    app(PreviewStatusReporter::class)->report($env);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/7/comments') && $request->method() === 'POST');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/statuses/'));
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && isset($request->data()['permissions']['statuses'])))->toHaveCount(1);
});

test('a branch with no open pull request gets no comment or status', function (): void {
    fakePreviewGitHub([openPull(state: 'closed')]);
    $env = previewStatusEnvironment(previewStatusSite());

    app(PreviewStatusReporter::class)->report($env);

    Http::assertNotSent(fn (Request $request): bool => in_array($request->method(), ['POST', 'PATCH'], true) && ! str_ends_with($request->url(), '/access_tokens'));
});

test('removing the environment after merge updates the comment on the merged pull request without adding one', function (): void {
    $site = previewStatusSite();
    $env = previewStatusEnvironment($site);
    fakePreviewGitHub([openPull(state: 'closed')], [
        ['id' => 502, 'user' => ['type' => 'Bot'], 'body' => "<!-- lifna-preview:{$env->id} -->\nold"],
    ]);
    $env->delete();

    app(PreviewStatusReporter::class)->report($env);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains((string) $request->data()['body'], '🗑️ **Test environment removed**'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/statuses/'));
});

test('sites without the Lifna GitHub App installed are left alone, even with a legacy token', function (): void {
    Http::fake(['https://api.github.com/repos/acme/settle/installation' => Http::response([], 404), '*' => Http::response([], 201)]);
    $site = previewStatusSite();
    $site->forceFill(['github_installation_id' => null, 'git_token' => 'gho_legacy'])->save();
    $env = previewStatusEnvironment($site);

    app(PreviewStatusReporter::class)->report($env);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/issues/') || str_contains($request->url(), '/statuses/'));
});

test('a test environment changing status queues a report, other environments do not', function (): void {
    $site = previewStatusSite();
    $env = previewStatusEnvironment($site, ['status' => 'provisioning']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active']);
    config()->set('lifna.github.preview_status', true);
    Queue::fake();

    $env->update(['health_message' => 'Cloning']);
    $production->update(['status' => 'deploying']);
    Queue::assertNothingPushed();

    $env->update(['status' => 'active']);
    Queue::assertPushedOn('default', ReportPreviewStatusJob::class, fn (ReportPreviewStatusJob $job): bool => $job->environmentId === $env->id);
});

test('creating a test environment queues a report', function (): void {
    config()->set('lifna.github.preview_status', true);
    Queue::fake();

    $env = previewStatusEnvironment(previewStatusSite(), ['status' => 'provisioning']);

    Queue::assertPushed(ReportPreviewStatusJob::class, fn (ReportPreviewStatusJob $job): bool => $job->environmentId === $env->id);
});

test('no report is queued when preview status is turned off', function (): void {
    config()->set('lifna.github.preview_status', false);
    Queue::fake();

    previewStatusEnvironment(previewStatusSite(), ['status' => 'provisioning'])->update(['status' => 'active']);

    Queue::assertNotPushed(ReportPreviewStatusJob::class);
});

test('opening a pull request for a branch that already has a test environment queues a report', function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = previewStatusSite();
    $env = previewStatusEnvironment($site);
    config()->set('lifna.github.preview_status', true);
    Queue::fake();

    $payload = [
        'action' => 'opened',
        'number' => 7,
        'repository' => ['full_name' => 'acme/settle'],
        'pull_request' => ['head' => ['ref' => 'feature-search', 'repo' => ['full_name' => 'acme/settle']]],
    ];

    $this->postJson(route('api.github.webhook'), $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'test-github-secret'),
    ])->assertOk()->assertJson(['reported' => 1]);

    Queue::assertPushed(ReportPreviewStatusJob::class, fn (ReportPreviewStatusJob $job): bool => $job->environmentId === $env->id);
});
