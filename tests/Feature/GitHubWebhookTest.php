<?php

use App\Jobs\DeployEnvironmentJob;
use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

function githubWebhookPayload(string $branch = 'feature-translations', string $repository = 'acme/settle-railway', string $sha = 'abc123'): array
{
    return [
        'ref' => "refs/heads/{$branch}",
        'after' => $sha,
        'repository' => ['full_name' => $repository],
        'head_commit' => ['message' => 'feat: update translations'],
    ];
}

function githubWebhookHeaders(array $payload, ?string $secret = 'test-github-secret'): array
{
    $body = json_encode($payload);

    return [
        'X-GitHub-Event' => 'push',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) $body, (string) $secret),
    ];
}

test('github push to manual environment creates a queued deployment', function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = Site::factory()->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'feature-translations',
        'branch' => 'feature-translations',
        'deploy_mode' => 'manual',
    ]);
    $payload = githubWebhookPayload();

    $this->postJson(route('api.github.webhook'), $payload, githubWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ok' => true, 'matched' => 1]);

    $deployment = Deployment::where('environment_id', $env->id)->first();

    expect($deployment)->not->toBeNull()
        ->and($deployment->status)->toBe('queued')
        ->and($deployment->trigger)->toBe('auto')
        ->and($deployment->commit_hash)->toBe('abc123')
        ->and($deployment->commit_message)->toBe('feat: update translations');

    $action = Action::where('environment_id', $env->id)->where('type', 'code_push')->first();

    expect($action)->not->toBeNull()
        ->and($action->activity_title)->toBe('Code pushed')
        ->and($action->type_label)->toBe('Code push')
        ->and($action->tone)->toBe('warning')
        ->and($action->status_icon)->toBe('lucide:github')
        ->and($action->metadata['deployment_status'])->toBe('queued')
        ->and($action->metadata['deployment_id'])->toBe($deployment->id)
        ->and($action->metadata['commit_hash'])->toBe('abc123')
        ->and($action->metadata['commit_url'])->toBe('https://github.com/acme/settle-railway/commit/abc123');
});

test('github push webhook is idempotent per commit and environment', function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = Site::factory()->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'git@github.com:acme/settle-railway.git',
    ]);
    Environment::factory()->for($site)->create([
        'branch' => 'feature-translations',
        'deploy_mode' => 'manual',
    ]);
    $payload = githubWebhookPayload();
    $headers = githubWebhookHeaders($payload);

    $this->postJson(route('api.github.webhook'), $payload, $headers)->assertOk();
    $this->postJson(route('api.github.webhook'), $payload, $headers)->assertOk();

    expect(Deployment::where('commit_hash', 'abc123')->count())->toBe(1);
    expect(Action::where('type', 'code_push')->where('metadata->commit_hash', 'abc123')->count())->toBe(1);
});

test('github push webhook ignores a delivery while the same commit is being recorded', function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = Site::factory()->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'git@github.com:acme/settle-railway.git',
    ]);
    $env = Environment::factory()->for($site)->create([
        'branch' => 'feature-translations',
        'deploy_mode' => 'manual',
    ]);
    $payload = githubWebhookPayload();
    $lock = Cache::lock("github-push:{$env->id}:abc123", 30);

    expect($lock->get())->toBeTrue();

    try {
        $this->postJson(route('api.github.webhook'), $payload, githubWebhookHeaders($payload))
            ->assertOk()
            ->assertJson(['ok' => true, 'matched' => 1]);
    } finally {
        $lock->release();
    }

    expect(Deployment::count())->toBe(0);
    expect(Action::where('type', 'code_push')->count())->toBe(0);
});

test('github push to unrelated branch does not queue deployment', function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = Site::factory()->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ]);
    Environment::factory()->for($site)->create([
        'branch' => 'feature-translations',
        'deploy_mode' => 'manual',
    ]);
    $payload = githubWebhookPayload(branch: 'other-branch');

    $this->postJson(route('api.github.webhook'), $payload, githubWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ok' => true, 'matched' => 0]);

    expect(Deployment::count())->toBe(0);
});

test('github webhook rejects invalid signatures', function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $payload = githubWebhookPayload();

    $this->postJson(route('api.github.webhook'), $payload, [
        'X-GitHub-Event' => 'push',
        'X-Hub-Signature-256' => 'sha256=bad',
    ])->assertUnauthorized();
});

test('github push to automatic environment dispatches a deploy job', function (): void {
    Queue::fake();
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = Site::factory()->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ]);
    Environment::factory()->for($site)->create([
        'branch' => 'develop',
        'deploy_mode' => 'auto',
    ]);
    $payload = githubWebhookPayload(branch: 'develop', sha: 'def456');

    $this->postJson(route('api.github.webhook'), $payload, githubWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ok' => true, 'matched' => 1]);

    Queue::assertPushed(DeployEnvironmentJob::class);
    $action = Action::where('type', 'code_push')->first();

    expect($action)->not->toBeNull()
        ->and($action->metadata['deployment_status'])->toBe('deploying')
        ->and($action->metadata['commit_url'])->toBe('https://github.com/acme/settle-railway/commit/def456');
});

test('github branch deletion push does not queue a deployment', function (): void {
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = Site::factory()->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'feature-translations',
        'branch' => 'feature-translations',
        'deploy_mode' => 'manual',
    ]);
    $payload = [...githubWebhookPayload(sha: str_repeat('0', 40)), 'deleted' => true, 'head_commit' => null];

    $this->postJson(route('api.github.webhook'), $payload, githubWebhookHeaders($payload))
        ->assertOk()
        ->assertJson(['ok' => true, 'ignored' => true]);

    expect(Deployment::where('environment_id', $env->id)->exists())->toBeFalse();
});
