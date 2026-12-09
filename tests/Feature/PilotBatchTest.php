<?php

use App\Enums\PilotTaskState;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Jobs\StartPilotEnvironmentJob;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
use App\Services\GitHubService;
use App\Services\PilotSecurityService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

test('one audit groups multiple packages and advisories into one preparation', function (): void {
    Queue::fake();
    Notification::fake();
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $payload = ['advisories' => [
        'drupal/core' => [['advisoryId' => 'CORE-1'], ['advisoryId' => 'CORE-2']],
        'drupal/pathauto' => [['advisoryId' => 'MODULE-1']],
    ]];
    $service = app(PilotSecurityService::class);
    $audit = $service->recordAudit($site, 'head', $payload);
    $service->recordAudit($site, 'head', $payload);
    $task = $site->pilotTasks()->sole();
    expect($task->security_audit_id)->toBe($audit->id)
        ->and($task->advisoryFindings())->toHaveCount(3);
    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, 1);
    $provisioner = fakePilotProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    (new PreparePilotSecurityUpdateJob($task->id))->handle(fakeProviderFactory(fakeRepositoryProvider()), $provisioner, app(BackupService::class));
    expect($provisioner->composerUpdates)->toBe([['drupal/core', 'drupal/core-*', 'drupal/pathauto']])
        ->and($site->environments()->where('type', 'update')->count())->toBe(1)
        ->and($task->refresh()->environment->status)->toBe('paused')
        ->and($task->environment->deploy_mode)->toBe('manual')
        ->and($task->state)->toBe(PilotTaskState::ReadyForReview)
        ->and($task->advisoryFindings()->pluck('fixed_version')->unique()->all())->toBe(['11.2.1']);
});

test('cancelled legacy findings can be included in a new grouped run', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $old = pilotSecurityTask($site);
    $old->transitionTo(PilotTaskState::Cancelled, 'Retired.');
    $audit = app(PilotSecurityService::class)->recordAudit($site, 'head', ['advisories' => [
        'drupal/core' => [['advisoryId' => 'SA-CORE-2026-001', 'installedVersion' => '11.2.0']],
    ]]);
    $new = PilotTask::where('security_audit_id', $audit->id)->sole();
    expect($new->advisoryFindings()->sole()->id)->toBe($old->security_finding_id);
    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, 1);
});

test('a cancelled preparation does not restart a legacy environment', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $task->transitionTo(PilotTaskState::Cancelled, 'Retired.');
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldNotReceive('createEnvironment');
    (new PreparePilotSecurityUpdateJob($task->id))->handle(fakeProviderFactory(fakeRepositoryProvider()), $provisioner, app(BackupService::class));
    expect($task->refresh()->state)->toBe(PilotTaskState::Cancelled);
});

test('manual preview start is authorised and queued once', function (): void {
    Queue::fake();
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $owner = User::factory()->create(['account_type' => 'customer']);
    $owner->assignRole('customer');
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'status' => 'paused']);
    $task->update(['environment_id' => $environment->id, 'state' => PilotTaskState::ReadyForReview]);
    $url = route('security-updates.start', [$site->slug, $task]);
    $this->actingAs(User::factory()->create())->post($url)->assertForbidden();
    $this->actingAs($owner)->get(route('security-updates.show', [$site->slug, $task]))
        ->assertOk()->assertSee('Start preview')->assertSee('Inactive')->assertDontSee('Open environment');
    $this->post($url)->assertRedirect();
    $this->post($url)->assertStatus(409);
    Queue::assertPushed(StartPilotEnvironmentJob::class, 1);
    expect($environment->refresh()->status)->toBe('provisioning');
    $action = $environment->actions()->latest()->firstOrFail();
    (new StartPilotEnvironmentJob($task->id, $action->id))->handle(app(SiteProvisioningService::class), app(App\Services\TraefikRouter::class));
    expect($environment->refresh()->status)->toBe('active')
        ->and($action->refresh()->status)->toBe('success');
});

test('legacy cleanup stops previews closes reviews and preserves data idempotently', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'branch' => $task->branch, 'status' => 'active']);
    $task->update(['environment_id' => $environment->id, 'state' => PilotTaskState::ReadyForReview, 'expires_at' => now()->subDay()]);
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('closeSecurityPullRequest')->once()->withArgs(fn (PilotTask $value): bool => $value->id === $task->id);
    app()->instance(GitHubService::class, $github);
    $this->artisan('lifna:deactivate-legacy-pilot')->assertSuccessful();
    $this->artisan('lifna:deactivate-legacy-pilot')->assertSuccessful();
    $this->artisan('lifna:cleanup-pilot-environments')->assertSuccessful();
    expect($task->refresh()->state)->toBe(PilotTaskState::Cancelled)
        ->and($environment->refresh()->status)->toBe('paused')
        ->and($environment->trashed())->toBeFalse()
        ->and($task->environment_id)->toBe($environment->id)
        ->and($task->events()->where('type', 'legacy_deactivated')->count())->toBe(1);
});

test('cleanup skips grouped runs and refuses a production environment', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main', 'status' => 'active']);
    $task->update(['environment_id' => $environment->id]);
    $this->artisan('lifna:deactivate-legacy-pilot')->assertFailed();
    expect($environment->refresh()->status)->toBe('active');
    $audit = app(PilotSecurityService::class)->recordAudit($site, 'head', ['advisories' => ['drupal/pathauto' => [['advisoryId' => 'NEW']]]]);
    $grouped = PilotTask::where('security_audit_id', $audit->id)->sole();
    $this->artisan('lifna:deactivate-legacy-pilot')->assertFailed();
    expect($grouped->refresh()->state)->toBe(PilotTaskState::Detected);
});

test('legacy cleanup verifies the exact GitHub PR before closing it', function (string $state, string $branch, bool $closes, bool $fails): void {
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_token' => 'fixture-token']);
    $task = pilotSecurityTask($site);
    $task->update(['pull_request_number' => '42']);
    Illuminate\Support\Facades\Http::fake([
        'api.github.com/repos/acme/site/pulls/42' => Illuminate\Support\Facades\Http::sequence()
            ->push(['state' => $state, 'merged_at' => null, 'head' => ['ref' => $branch === 'matching' ? $task->branch : $branch, 'repo' => ['full_name' => 'acme/site']]])
            ->push(['state' => 'closed']),
    ]);
    if ($fails) {
        expect(fn () => app(GitHubService::class)->closeSecurityPullRequest($task))->toThrow(RuntimeException::class);
    } else {
        app(GitHubService::class)->closeSecurityPullRequest($task);
    }
    Illuminate\Support\Facades\Http::assertSentCount($closes ? 2 : 1);
    if ($closes) {
        Illuminate\Support\Facades\Http::assertSent(fn ($request): bool => $request->method() === 'PATCH' && $request['state'] === 'closed');
    }
})->with([
    'open matching review' => ['open', 'matching', true, false],
    'already closed review' => ['closed', 'matching', false, false],
    'unrelated review' => ['open', 'unrelated', false, true],
]);

test('cleanup failure remains retryable after the environment is stopped', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'branch' => $task->branch]);
    $task->update(['environment_id' => $environment->id]);
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('closeSecurityPullRequest')->once()->andThrow(new RuntimeException('GitHub unavailable'));
    app()->instance(GitHubService::class, $github);
    $this->artisan('lifna:deactivate-legacy-pilot')->assertFailed();
    expect($environment->refresh()->status)->toBe('paused')
        ->and($task->events()->where('type', 'legacy_deactivated')->exists())->toBeFalse();
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('closeSecurityPullRequest')->once();
    app()->instance(GitHubService::class, $github);
    $this->artisan('lifna:deactivate-legacy-pilot')->assertSuccessful();
});

test('paused previews are excluded from public routing', function (): void {
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'status' => 'paused', 'url' => 'https://paused-preview.example.test', 'server_path' => 'preview-data']);
    $path = tempnam(sys_get_temp_dir(), 'pilot-routes-');
    try {
        $router = new App\Services\TraefikRouter($path);
        $router->regenerate();
        expect(file_get_contents($path))->not->toContain('paused-preview.example.test');
        $environment->update(['status' => 'active']);
        $router->regenerate();
        expect(file_get_contents($path))->toContain('paused-preview.example.test');
    } finally {
        unlink($path);
    }
});

test('terminal preparation failure stops its preview', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'status' => 'active']);
    $task->update(['environment_id' => $environment->id, 'state' => PilotTaskState::Testing]);
    (new PreparePilotSecurityUpdateJob($task->id))->failed(new RuntimeException('Worker timed out.'));
    expect($environment->refresh()->status)->toBe('paused')
        ->and($task->refresh()->state)->toBe(PilotTaskState::NeedsReview);
});

test('paused status rollback retains inactive environments', function (): void {
    $environment = Environment::factory()->create(['status' => 'paused']);
    $migration = require database_path('migrations/2026_09_06_000002_add_paused_environment_status.php');
    $migration->down();
    expect($environment->refresh()->status)->toBe('suspended');
    $migration->up();
});

test('grouped finding schema can roll back and migrate again', function (): void {
    $migration = require database_path('migrations/2026_09_06_000001_group_pilot_security_findings.php');
    $sharedAudit = require database_path('migrations/2026_12_10_000000_allow_reruns_to_share_pilot_audit.php');
    $sharedAudit->down();
    $migration->down();
    expect(Illuminate\Support\Facades\Schema::hasColumn('pilot_tasks', 'security_audit_id'))->toBeFalse();
    $migration->up();
    $sharedAudit->up();
    expect(Illuminate\Support\Facades\Schema::hasTable('pilot_task_findings'))->toBeTrue()
        ->and(Illuminate\Support\Facades\Schema::hasColumn('pilot_tasks', 'security_audit_id'))->toBeTrue();
});

test('manual startup refuses mismatched environments without stopping them', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'status' => 'active']);
    $task->update(['state' => PilotTaskState::ReadyForReview, 'environment_id' => $environment->id]);
    $action = app(App\Services\ActionRecorder::class)->start('restart', $site, $environment, null, 'Start preview');
    $provisioner = Mockery::mock(SiteProvisioningService::class);
    $provisioner->shouldNotReceive('resumeEnvironment');
    $provisioner->shouldNotReceive('pauseEnvironment');
    expect(fn () => (new StartPilotEnvironmentJob($task->id, $action->id))->handle($provisioner, app(App\Services\TraefikRouter::class)))->toThrow(RuntimeException::class);
    expect($environment->refresh()->status)->toBe('active');
});

test('real pause distinguishes missing containers from Docker access failures', function (string $output, bool $success): void {
    $fakeDocker = tempnam(sys_get_temp_dir(), 'pilot-docker-');
    file_put_contents($fakeDocker, "#!/bin/sh\nprintf '%s\\n' " . escapeshellarg($output) . " >&2\nexit 1\n");
    chmod($fakeDocker, 0755);
    config(['lifna.docker.binary' => $fakeDocker]);
    $environment = Environment::factory()->create(['type' => 'update']);
    try {
        $result = (new App\Services\RealSiteProvisioningService)->pauseEnvironment($environment);
        expect($result['success'])->toBe($success);
    } finally {
        unlink($fakeDocker);
    }
})->with([
    'missing container' => ['Error: No such object: preview', true],
    'denied socket' => ['permission denied while connecting to Docker', false],
    'daemon unavailable' => ['Cannot connect to the Docker daemon', false],
]);
