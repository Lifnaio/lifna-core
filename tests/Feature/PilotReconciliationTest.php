<?php

use App\Enums\PilotTaskState;
use App\Jobs\ReconcilePilotUpdatesJob;
use App\Models\Environment;
use App\Models\Site;
use App\Services\PilotLockAuditor;
use App\Services\PilotReconciliationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

function pilotReconciliationGitHub(Site $site, array $audit = ['advisories' => []], bool $moved = false): void
{
    $site->update(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Http::fake([
        'api.github.com/repos/acme/site/commits/main' => Http::sequence()->push(['sha' => str_repeat('a', 40)])->push(['sha' => str_repeat($moved ? 'b' : 'a', 40)]),
        'api.github.com/repos/acme/site/contents/composer.lock*' => Http::response(['encoding' => 'base64', 'content' => base64_encode('{"packages":[],"packages-dev":[]}')]),
        'api.github.com/repos/acme/site/pulls/12' => Http::response(['state' => 'open', 'head' => ['ref' => $site->pilotTasks()->firstOrFail()->branch, 'repo' => ['full_name' => 'acme/site']]]),
    ]);
    Process::fake(['*' => Process::result(output: json_encode($audit), exitCode: $audit['advisories'] === [] ? 0 : 1)]);
}

test('Pilot resolves every advisory on current main, closes the PR and deletes the preview', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $other = $task->finding->replicate();
    $other->advisory_id = 'OTHER';
    $other->save();
    $task->findings()->sync([$task->security_finding_id, $other->id]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'branch' => $task->branch, 'status' => 'active']);
    $task->update(['state' => PilotTaskState::ReadyForReview, 'environment_id' => $env->id, 'pull_request_number' => '12']);
    pilotReconciliationGitHub($site);
    app(PilotReconciliationService::class)->reconcile($site);
    app(PilotReconciliationService::class)->reconcile($site);
    expect($task->refresh()->state)->toBe(PilotTaskState::Resolved)
        ->and($env->refresh()->trashed())->toBeTrue()
        ->and($task->environment_id)->toBeNull()
        ->and($task->events()->where('type', 'resolved_on_default_branch')->count())->toBe(1)
        ->and($task->events()->where('type', 'environment_cleaned')->count())->toBe(1);
    Http::assertSentCount(5);
    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH' && $request['state'] === 'closed');
    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), 'contents/composer.lock') && $request['ref'] === str_repeat('a', 40));
    Process::assertRan(fn ($process): bool => in_array('--locked', $process->command, true) && in_array('--no-plugins', $process->command, true));
});

test('Pilot keeps the grouped PR open while any included advisory remains', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $other = $task->finding->replicate();
    $other->advisory_id = 'OTHER';
    $other->save();
    $task->findings()->sync([$task->security_finding_id, $other->id]);
    $task->update(['state' => PilotTaskState::ReadyForReview, 'pull_request_number' => '12']);
    pilotReconciliationGitHub($site, ['advisories' => ['drupal/core' => [['advisoryId' => 'OTHER']]]]);
    app(PilotReconciliationService::class)->reconcile($site);
    expect($task->refresh()->state)->toBe(PilotTaskState::ReadyForReview);
    Http::assertSentCount(2);
});

test('Pilot retries if main changes during its audit without closing the PR', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    pilotReconciliationGitHub($site, moved: true);
    expect(fn () => app(PilotReconciliationService::class)->reconcile($site))->toThrow(RuntimeException::class, 'changed during audit');
    expect($task->refresh()->state)->toBe(PilotTaskState::Detected);
});

test('Pilot does not resolve on malformed or failed audit results', function (string $output, int $exitCode): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    pilotReconciliationGitHub($site);
    Process::fake(['*' => Process::result(output: $output, exitCode: $exitCode)]);
    expect(fn () => app(PilotReconciliationService::class)->reconcile($site))->toThrow(RuntimeException::class);
    expect($task->refresh()->state)->toBe(PilotTaskState::Detected);
    Http::assertSentCount(2);
})->with([['{}', 0], ['{"advisories":[]}', 255], ['{"advisories":{"drupal/core":[{}]}}', 1], ['network failure', 1]]);

test('Pilot reconciliation retries when preparation holds its task lock', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    pilotReconciliationGitHub($site);
    $lock = Cache::lock('pilot-preparation:' . $task->id, 60);
    $lock->get();
    try {
        expect(fn () => app(PilotReconciliationService::class)->reconcile($site))->toThrow(RuntimeException::class, 'busy');
        expect($task->refresh()->state)->toBe(PilotTaskState::Detected);
    } finally {
        $lock->release();
    }
});

test('Pilot refuses to pause a production environment during reconciliation', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $env = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'status' => 'active']);
    $task->update(['environment_id' => $env->id]);
    pilotReconciliationGitHub($site);
    expect(fn () => app(PilotReconciliationService::class)->reconcile($site))->toThrow(RuntimeException::class, 'does not match');
    expect($env->refresh()->status)->toBe('active');
});

test('Pilot cannot audit invalid lock files and never starts Composer', function (): void {
    Process::fake();
    expect(fn () => app(PilotLockAuditor::class)->audit('{}'))->toThrow(RuntimeException::class);
    Process::assertNothingRan();
});

test('Pilot reconciles only real pushes to the configured default branch independently of deployment', function (): void {
    Queue::fake();
    config()->set('lifna.github.webhook_secret', 'test-github-secret');
    $site = Site::factory()->create(['type' => 'github', 'status' => 'active', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/settle-railway.git', 'git_default_branch' => 'trunk']);
    foreach ([['trunk', str_repeat('a', 40)], ['main', str_repeat('b', 40)], ['trunk', str_repeat('0', 40)]] as [$branch, $sha]) {
        $payload = githubWebhookPayload($branch, sha: $sha);
        $this->postJson(route('api.github.webhook'), $payload, githubWebhookHeaders($payload))->assertOk();
    }
    Queue::assertPushed(ReconcilePilotUpdatesJob::class, 1);
    Queue::assertPushed(ReconcilePilotUpdatesJob::class, fn ($job): bool => $job->siteId === $site->id);
});

test('isolated Pilot audit includes the Drupal advisory repository without repository scripts', function (): void {
    Process::fake(function ($process) {
        $manifest = json_decode(file_get_contents($process->path . '/composer.json'), true);
        expect($manifest['repositories'])->toBe([['type' => 'composer', 'url' => 'https://packages.drupal.org/8']])
            ->and($manifest['config']['allow-plugins'])->toBeFalse()
            ->and($manifest)->not->toHaveKey('scripts');

        return Process::result(output: '{"advisories":[]}');
    });
    expect(app(PilotLockAuditor::class)->audit('{"packages":[],"packages-dev":[]}'))->toBe([]);
});

test('manual Pilot startup waits for reconciliation and refuses a resolved task afterwards', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'status' => 'paused']);
    $task->update(['environment_id' => $environment->id, 'state' => PilotTaskState::ReadyForReview]);
    app(App\Services\PilotEnvironmentService::class)->queueStart($task, $site->user);
    $action = $environment->actions()->latest()->firstOrFail();
    $job = new App\Jobs\StartPilotEnvironmentJob($task->id, $action->id);
    $job->withFakeQueueInteractions();
    $lock = Cache::lock('pilot-preparation:' . $task->id, 60);
    $lock->get();
    try {
        $job->handle(app(App\Services\SiteProvisioningService::class), app(App\Services\TraefikRouter::class));
        $job->assertReleased(60);
    } finally {
        $lock->release();
    }
    $task->transitionTo(PilotTaskState::Resolved, 'Resolved on main.');
    $environment->refresh()->update(['status' => 'paused']);
    expect(fn () => $job->handle(app(App\Services\SiteProvisioningService::class), app(App\Services\TraefikRouter::class)))->toThrow(RuntimeException::class, 'no longer available');
    expect($environment->refresh()->status)->toBe('paused');
});
