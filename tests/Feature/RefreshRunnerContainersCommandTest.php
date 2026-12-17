<?php

use App\Enums\PilotTaskState;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Notifications\RunnerRolloutFailedNotification;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\RunnerRolloutService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

function fakeRunnerDocker(string $containerImage, string $currentImage): array
{
    $dir = storage_path('framework/testing/runner-refresh-' . Str::random(8));
    File::ensureDirectoryExists($dir);
    $log = $dir . '/calls.log';
    file_put_contents($dir . '/docker', <<<SH
#!/usr/bin/env sh
printf '%s\\n' "\$*" >> '{$log}'
if [ "\$1" = "inspect" ]; then echo '{$containerImage}'; exit 0; fi
if [ "\$1" = "image" ]; then echo '{$currentImage}'; exit 0; fi
exit 0
SH);
    chmod($dir . '/docker', 0755);
    config(['lifna.docker.binary' => $dir . '/docker']);

    return [$dir, $log];
}

test('a container on the current runner image is left alone', function (): void {
    [$dir, $log] = fakeRunnerDocker('sha256:new', 'sha256:new');
    $env = Environment::factory()->for(Site::factory()->create(['slug' => 'demo']))->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->refreshRunnerContainer($env, recreate: true);

    expect($result['success'])->toBeTrue()
        ->and($result['stale'])->toBeFalse()
        ->and($result['recreated'])->toBeFalse()
        ->and(file($log, FILE_IGNORE_NEW_LINES))->each->not->toStartWith('rm ');

    File::deleteDirectory($dir);
});

test('a container on an older runner image is reported without recreate', function (): void {
    [$dir, $log] = fakeRunnerDocker('sha256:old', 'sha256:new');
    $env = Environment::factory()->for(Site::factory()->create(['slug' => 'demo']))->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->refreshRunnerContainer($env);

    expect($result['success'])->toBeTrue()
        ->and($result['stale'])->toBeTrue()
        ->and($result['recreated'])->toBeFalse()
        ->and(file_get_contents($log))->not->toContain('run -d');

    File::deleteDirectory($dir);
});

test('refresh command recreates only stale active environments', function (): void {
    $site = Site::factory()->create(['slug' => 'demo', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'dev', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'old', 'status' => 'paused']);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $calls = [];

        public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
        {
            $this->calls[] = [$env->slug, $recreate];
            $stale = $env->slug === 'main';

            return ['success' => true, 'stale' => false, 'recreated' => $stale && $recreate, 'output' => ''];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true])
        ->expectsOutput('demo/main: updated.')
        ->expectsOutput('demo/dev: current.')
        ->expectsOutput('Checked 2 environment(s). Updated: 1. Current: 1. Still on an older image: 0. Rolled back: 0. Failed: 0. Skipped: 0.')
        ->assertExitCode(0);

    expect($provisioner->calls)->toBe([['main', true], ['dev', true]]);
});

test('refresh command fails when an environment cannot be checked', function (): void {
    $site = Site::factory()->create(['slug' => 'demo', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
        {
            return ['success' => false, 'stale' => false, 'recreated' => false, 'output' => 'Could not inspect lifna-demo-main'];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers')
        ->expectsOutput('demo/main: Could not inspect lifna-demo-main')
        ->assertExitCode(1);
});

test('refresh command keeps going after an environment throws and reports skipped ones', function (): void {
    $site = Site::factory()->create(['slug' => 'demo', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'pod', 'status' => 'active']);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
        {
            if ($env->slug === 'main') {
                throw new RuntimeException('docker unavailable');
            }

            return ['success' => true, 'stale' => false, 'recreated' => false, 'skipped' => true, 'output' => 'Runs on a Pod.'];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--continue-on-failure' => true])
        ->expectsOutput('demo/main: docker unavailable')
        ->expectsOutput('demo/pod: skipped. Runs on a Pod.')
        ->assertExitCode(1);
});

function recordingRefresher(array $unhealthy = []): MockSiteProvisioningService
{
    return new class($unhealthy) extends MockSiteProvisioningService
    {
        public array $calls = [];

        public function __construct(private readonly array $unhealthy) {}

        public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
        {
            $this->calls[] = $env->site->slug . '/' . $env->slug;

            return ['success' => true, 'stale' => ! $recreate, 'recreated' => $recreate, 'output' => ''];
        }

        public function runHealthCheck(Environment $env): array
        {
            $bad = in_array($env->site->slug . '/' . $env->slug, $this->unhealthy, true);

            return ['success' => ! $bad, 'http_status' => $bad ? 502 : 200, 'drush_status' => ! $bad, 'message' => $bad ? 'Health check failed (HTTP 502).' : 'ok'];
        }
    };
}

test('refresh command recreates the canary first and then the rest', function (): void {
    foreach (['alpha', 'canary', 'beta'] as $slug) {
        Environment::factory()->for(Site::factory()->create(['slug' => $slug, 'status' => 'active']))->create(['slug' => 'main', 'status' => 'active']);
    }
    $provisioner = recordingRefresher();
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--canary' => 'canary/main'])
        ->expectsOutput('canary/main: updated.')
        ->expectsOutput('Checked 3 environment(s). Updated: 3. Current: 0. Still on an older image: 0. Rolled back: 0. Failed: 0. Skipped: 0.')
        ->assertExitCode(0);

    expect($provisioner->calls)->toBe(['canary/main', 'alpha/main', 'beta/main']);
});

test('refresh command touches nothing else when the canary comes back unhealthy', function (): void {
    foreach (['alpha', 'canary'] as $slug) {
        Environment::factory()->for(Site::factory()->create(['slug' => $slug, 'status' => 'active']))->create(['slug' => 'main', 'status' => 'active']);
    }
    $provisioner = recordingRefresher(['canary/main']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--canary' => 'canary/main'])
        ->expectsOutput('canary/main: updated but unhealthy. Health check failed (HTTP 502).')
        ->expectsOutput('Canary failed; no other environment was touched.')
        ->assertExitCode(1);

    expect($provisioner->calls)->toBe(['canary/main']);
});

test('refresh command refuses a canary that is not an active environment', function (): void {
    app()->instance(SiteProvisioningService::class, recordingRefresher());

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--canary' => 'missing/main'])
        ->expectsOutput('Canary missing/main is not an active environment.')
        ->assertExitCode(1);
});

test('refresh command stops at the first unhealthy environment when asked to', function (): void {
    foreach (['alpha', 'beta', 'gamma'] as $slug) {
        Environment::factory()->for(Site::factory()->create(['slug' => $slug, 'status' => 'active']))->create(['slug' => 'main', 'status' => 'active']);
    }
    $provisioner = recordingRefresher(['beta/main']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--stop-on-failure' => true])
        ->expectsOutput('beta/main: updated but unhealthy. Health check failed (HTTP 502).')
        ->expectsOutput('Stopping at the first failure.')
        ->assertExitCode(1);

    expect($provisioner->calls)->toBe(['alpha/main', 'beta/main']);
});

test('refresh command recreates test environments before production ones', function (): void {
    $site = Site::factory()->create(['slug' => 'demo', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'dev', 'type' => 'development', 'status' => 'active']);
    Environment::factory()->for($site)->create(['slug' => 'pr-12', 'type' => 'preview', 'status' => 'active']);
    $provisioner = recordingRefresher(['demo/dev']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--stop-on-failure' => true])
        ->expectsOutput('Stopping at the first failure.')
        ->assertExitCode(1);

    expect($provisioner->calls)->toBe(['demo/dev']);
});

test('refresh command leaves previews that a Pilot run is still testing alone', function (): void {
    $site = Site::factory()->create(['slug' => 'demo', 'status' => 'active']);
    $testing = Environment::factory()->for($site)->create(['slug' => 'pilot-security-run-1', 'type' => 'update', 'status' => 'active']);
    $waiting = Environment::factory()->for($site)->create(['slug' => 'pilot-security-run-2', 'type' => 'update', 'status' => 'active']);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'state' => PilotTaskState::Testing->value, 'environment_id' => $testing->id]);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'state' => PilotTaskState::ReadyForReview->value, 'environment_id' => $waiting->id]);
    $provisioner = recordingRefresher();
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true])
        ->expectsOutput('demo/pilot-security-run-1: skipped. A Pilot security run is using it.')
        ->expectsOutput('demo/pilot-security-run-2: updated.')
        ->assertExitCode(0);

    expect($provisioner->calls)->toBe(['demo/pilot-security-run-2']);
});

test('a failed rollout is recorded and emailed to admins', function (): void {
    Notification::fake();
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    Environment::factory()->for(Site::factory()->create(['slug' => 'demo', 'status' => 'active']))->create(['slug' => 'main', 'status' => 'active']);
    app()->instance(SiteProvisioningService::class, recordingRefresher(['demo/main']));

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--stop-on-failure' => true])->assertExitCode(1);

    $last = app(RunnerRolloutService::class)->lastResult();
    expect($last['ok'])->toBeFalse()
        ->and($last['summary'])->toBe('Checked 1 environment(s). Updated: 1. Current: 0. Still on an older image: 0. Rolled back: 0. Failed: 1. Skipped: 0.')
        ->and($last['details'])->toContain('demo/main: updated but unhealthy.');
    Notification::assertSentTo($admin, RunnerRolloutFailedNotification::class, fn ($n): bool => str_contains((string) $n->report, 'demo/main: updated but unhealthy.'));
});

test('a successful rollout is recorded without emailing anyone', function (): void {
    Notification::fake();
    Environment::factory()->for(Site::factory()->create(['slug' => 'demo', 'status' => 'active']))->create(['slug' => 'main', 'status' => 'active']);
    app()->instance(SiteProvisioningService::class, recordingRefresher());

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true])->assertExitCode(0);

    expect(app(RunnerRolloutService::class)->lastResult()['ok'])->toBeTrue();
    Notification::assertNothingSent();
});

test('only one rollout restarts sites at a time', function (): void {
    Environment::factory()->for(Site::factory()->create(['slug' => 'demo', 'status' => 'active']))->create(['slug' => 'main', 'status' => 'active']);
    $provisioner = recordingRefresher();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $lock = app(RunnerRolloutService::class)->lock();
    $lock->get();

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true])
        ->expectsOutput('Another runner rollout is already in progress.')
        ->assertExitCode(0);

    expect($provisioner->calls)->toBe([]);
    $lock->release();
});

function outcomeRefresher(array $outcomes, array $unhealthy = []): MockSiteProvisioningService
{
    return new class($outcomes, $unhealthy) extends MockSiteProvisioningService
    {
        public array $calls = [];

        public array $images = [];

        public function __construct(private readonly array $outcomes, private readonly array $unhealthy) {}

        public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
        {
            $label = $env->site->slug . '/' . $env->slug;
            $this->calls[] = [$label, $recreate];
            $this->images[$label] = app(App\Services\RunnerImageResolver::class)->resolve('ghcr.io/lifnaio/drupal-runner:8.4');
            $outcome = $this->outcomes[$label] ?? ($recreate ? 'updated' : null);

            return [
                'success' => in_array($outcome, ['updated', 'already_current', null], true),
                'stale' => ! in_array($outcome, ['updated', 'already_current'], true),
                'recreated' => $outcome === 'updated',
                'outcome' => $outcome,
                'output' => "{$label} {$outcome}",
            ];
        }

        public function runHealthCheck(Environment $env): array
        {
            $bad = in_array($env->site->slug . '/' . $env->slug, $this->unhealthy, true);

            return ['success' => ! $bad, 'message' => $bad ? 'Health check failed (HTTP 502).' : 'ok'];
        }
    };
}

function rolloutSites(array $slugs): void
{
    foreach ($slugs as $slug) {
        Environment::factory()->for(Site::factory()->create(['slug' => $slug, 'status' => 'active']))->create(['slug' => 'main', 'status' => 'active', 'type' => 'development']);
    }
}

test('a rolled back environment stops the rest of a security rollout', function (): void {
    rolloutSites(['alpha', 'beta', 'gamma']);
    $provisioner = outcomeRefresher(['beta/main' => 'rolled_back']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true])
        ->expectsOutput('beta/main: rolled back, still on the old runner. beta/main rolled_back')
        ->expectsOutput('Stopping at the first failure.')
        ->expectsOutput('Checked 2 environment(s). Updated: 1. Current: 0. Still on an older image: 1. Rolled back: 1. Failed: 0. Skipped: 0.')
        ->assertExitCode(1);

    expect(array_column($provisioner->calls, 0))->toBe(['alpha/main', 'beta/main']);
});

test('continue on failure goes past a rollback but never past unknown recovery', function (): void {
    rolloutSites(['alpha', 'beta', 'gamma', 'delta']);
    $provisioner = outcomeRefresher(['alpha/main' => 'rolled_back', 'beta/main' => 'preflight_failed', 'gamma/main' => 'recovery_pending']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--continue-on-failure' => true])
        ->expectsOutput('Stopping: recovery of that environment is incomplete or unknown.')
        ->expectsOutput('Checked 3 environment(s). Updated: 0. Current: 0. Still on an older image: 3. Rolled back: 1. Failed: 2. Skipped: 0.')
        ->assertExitCode(1);

    expect(array_column($provisioner->calls, 0))->toBe(['alpha/main', 'beta/main', 'gamma/main']);
});

test('a failed rollback stops the rollout even when continuing on failure', function (): void {
    rolloutSites(['alpha', 'beta']);
    $provisioner = outcomeRefresher(['alpha/main' => 'rollback_failed']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--continue-on-failure' => true])
        ->expectsOutput('alpha/main: rollback_failed. alpha/main rollback_failed')
        ->assertExitCode(1);

    expect(array_column($provisioner->calls, 0))->toBe(['alpha/main']);
});

test('an already current canary must still be healthy', function (): void {
    rolloutSites(['canary', 'alpha']);
    $provisioner = outcomeRefresher(['canary/main' => 'already_current'], ['canary/main']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--canary' => 'canary/main'])
        ->expectsOutput('canary/main: current but unhealthy. Health check failed (HTTP 502).')
        ->expectsOutput('Canary failed; no other environment was touched.')
        ->expectsOutput('Checked 1 environment(s). Updated: 0. Current: 1. Still on an older image: 0. Rolled back: 0. Failed: 1. Skipped: 0.')
        ->assertExitCode(1);

    expect(array_column($provisioner->calls, 0))->toBe(['canary/main']);
});

test('a rolled back canary stops the rollout', function (): void {
    rolloutSites(['canary', 'alpha']);
    $provisioner = outcomeRefresher(['canary/main' => 'rolled_back']);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--canary' => 'canary/main'])
        ->expectsOutput('Canary failed; no other environment was touched.')
        ->assertExitCode(1);

    expect(array_column($provisioner->calls, 0))->toBe(['canary/main']);
});

test('the listing never asks for an update', function (): void {
    rolloutSites(['alpha', 'beta']);
    $provisioner = outcomeRefresher([]);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers')
        ->expectsOutput('alpha/main: on an older runner image.')
        ->assertExitCode(0);

    expect(array_column($provisioner->calls, 1))->toBe([false, false]);
});

function podRolloutSites(array $slugs): void
{
    $pod = App\Models\Server::factory()->create(['slug' => 'pod-1', 'capabilities' => ['environment.ensure@1', 'environment.refresh-runner@1']]);
    foreach ($slugs as $slug) {
        Environment::factory()->for(Site::factory()->create(['slug' => $slug, 'status' => 'active', 'php_version' => '8.4']))
            ->create(['slug' => 'main', 'status' => 'active', 'type' => 'development', 'server_id' => $pod->id]);
    }
    config(['lifna.docker.runner_images' => ['8.4' => 'ghcr.io/lifnaio/drupal-runner:8.4'] + config('lifna.docker.runner_images'), 'lifna.supported_php_versions' => ['8.3', '8.4', '8.5']]);
}

test('a rollout pins every environment to the digest it resolved at the start', function (): void {
    podRolloutSites(['alpha', 'beta']);
    $first = 'sha256:' . str_repeat('1', 64);
    Illuminate\Support\Facades\Cache::flush();
    Illuminate\Support\Facades\Http::fake([
        'ghcr.io/token*' => Illuminate\Support\Facades\Http::response(['token' => 'anon']),
        // The tag moves after the first lookup; the rollout must not follow it.
        'ghcr.io/v2/*' => Illuminate\Support\Facades\Http::sequence()
            ->push('', 200, ['Docker-Content-Digest' => $first])
            ->whenEmpty(Illuminate\Support\Facades\Http::response('', 200, ['Docker-Content-Digest' => 'sha256:' . str_repeat('2', 64)])),
    ]);
    $provisioner = outcomeRefresher([]);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true])
        ->expectsOutput("Target for ghcr.io/lifnaio/drupal-runner:8.4: ghcr.io/lifnaio/drupal-runner:8.4@{$first}")
        ->assertExitCode(0);

    expect(array_values($provisioner->images))->toBe(["ghcr.io/lifnaio/drupal-runner:8.4@{$first}", "ghcr.io/lifnaio/drupal-runner:8.4@{$first}"]);
});

test('a rollout without a trusted digest touches nothing', function (): void {
    podRolloutSites(['alpha']);
    Illuminate\Support\Facades\Cache::flush();
    Illuminate\Support\Facades\Http::fake(['ghcr.io/*' => Illuminate\Support\Facades\Http::response('', 503)]);
    $provisioner = outcomeRefresher([]);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true])
        ->expectsOutputToContain('No trusted digest for ghcr.io/lifnaio/drupal-runner:8.4')
        ->assertExitCode(1);

    expect($provisioner->calls)->toBe([]);
});

test('minimum php versions must be real versions', function (): void {
    rolloutSites(['alpha']);
    app()->instance(SiteProvisioningService::class, outcomeRefresher([]));

    $this->artisan('lifna:refresh-runner-containers', ['--recreate' => true, '--minimum-php' => 'latest'])
        ->expectsOutputToContain('--minimum-php needs versions like 8.3.31')
        ->assertExitCode(1);
});
