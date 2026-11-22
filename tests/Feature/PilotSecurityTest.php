<?php

use App\Enums\PilotTaskState;
use App\Jobs\EnsureTenantCertificatesJob;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Notifications\PilotSecurityNeedsReviewNotification;
use App\Notifications\PilotSecurityReadyNotification;
use App\Services\BackupService;
use App\Services\ComposerAuditParser;
use App\Services\PilotSecurityService;
use App\Services\Repositories\RepositoryProvider;
use App\Services\Repositories\RepositoryProviderFactory;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('Pilot Security Updates is enabled by default', function (): void {
    expect(Site::factory()->create()->pilot_security_updates_enabled)->toBeTrue();
});

test('composer audit parser handles no one and multiple advisories', function (): void {
    $parser = app(ComposerAuditParser::class);
    expect($parser->parse(['advisories' => []]))->toBe([]);

    $parsed = $parser->parse(['advisories' => [
        'drupal/core' => [[
            'advisoryId' => 'PKSA-one', 'title' => 'Core issue', 'affectedVersions' => '<11.2.1',
            'cve' => 'CVE-2026-0001', 'link' => 'https://example.test/one', 'severity' => 'high',
        ]],
        'drupal/pathauto' => [[
            'advisoryId' => 'PKSA-two', 'title' => 'Module issue', 'affectedVersions' => '<1.14',
        ]],
    ]]);

    expect($parsed)->toHaveCount(2)
        ->and($parsed[0])->toMatchArray(['package' => 'drupal/core', 'advisory_id' => 'PKSA-one', 'cve' => 'CVE-2026-0001'])
        ->and($parsed[1]['package'])->toBe('drupal/pathauto');
});

test('audit finding creation and remediation dispatch are idempotent', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $payload = ['advisories' => ['drupal/core' => [[
        'advisoryId' => 'SA-CORE-2026-001', 'title' => 'Security update', 'affectedVersions' => '<11.2.1',
    ]]]];

    app(PilotSecurityService::class)->recordAudit($site, 'abc123', $payload);
    app(PilotSecurityService::class)->recordAudit($site, 'abc123', $payload);

    expect($site->securityAudits()->count())->toBe(2)
        ->and($site->securityFindings()->count())->toBe(1)
        ->and($site->pilotTasks()->count())->toBe(1)
        ->and($site->pilotEvents()->where('type', 'advisory_detected')->count())->toBe(1);
    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, 1);
});

test('branch names are deterministic and sanitised', function (): void {
    expect(PilotSecurityService::branchName('drupal/core-recommended', 'SA-CORE-2026-001'))
        ->toBe('pilot/security/drupal-core-recommended-sa-core-2026-001');
});

test('state transitions are explicit and idempotent', function (): void {
    $site = Site::factory()->create();
    $finding = SecurityFinding::create([
        'site_id' => $site->id, 'security_audit_id' => $site->securityAudits()->create([
            'status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now(),
        ])->id,
        'package' => 'drupal/core', 'advisory_id' => 'SA-1', 'status' => 'actionable', 'detected_at' => now(),
    ]);
    $task = PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id]);

    $task->transitionTo(PilotTaskState::Planning, 'Planning.');
    $task->transitionTo(PilotTaskState::Planning, 'Still planning.');
    expect($task->refresh()->state)->toBe(PilotTaskState::Planning)
        ->and($task->events()->count())->toBe(2);

    expect(fn () => $task->transitionTo(PilotTaskState::ReadyForReview, 'Unsafe skip.'))->toThrow(LogicException::class);
});

test('customer can disable Pilot and disabled audits cannot be queued manually', function (): void {
    Queue::fake();
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->post(route('security-updates.settings', $site->slug), [
        'pilot_security_updates_enabled' => '0',
    ])->assertRedirect();

    expect($site->refresh()->pilot_security_updates_enabled)->toBeFalse()
        ->and($site->pilotEvents()->where('type', 'feature_disabled')->exists())->toBeTrue();

    $this->actingAs($user)->post(route('security-updates.check', $site->slug))->assertSessionHasErrors('pilot');
    Queue::assertNotPushed(SecurityUpdateCheckJob::class);
});

test('another customer cannot view or change Pilot settings', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $owner->assignRole('customer');
    $intruder = User::factory()->create(['account_type' => 'customer']);
    $intruder->assignRole('customer');
    $site = Site::factory()->create(['user_id' => $owner->id]);

    $this->actingAs($intruder)->get(route('security-updates.index', $site->slug))->assertForbidden();
    $this->actingAs($intruder)->post(route('security-updates.settings', $site->slug), ['pilot_security_updates_enabled' => 0])->assertForbidden();
    expect($site->refresh()->pilot_security_updates_enabled)->toBeTrue();
});

test('failed audit remains distinguishable from a secure audit', function (): void {
    $site = Site::factory()->create();
    $audit = app(PilotSecurityService::class)->recordAudit($site, 'abc', 'not-json');

    expect($audit->status)->toBe('failed')->and($audit->failure)->not->toBeNull();
});

test('preparation creates one branch, updates dependencies, validates and notifies when ready', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $provider = fakeRepositoryProvider(review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42']);
    $provisioner = fakePilotProvisioner();
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory($provider));
    app()->instance(SiteProvisioningService::class, $provisioner);

    app(PreparePilotSecurityUpdateJob::class, ['taskId' => $task->id])->handle(app(RepositoryProviderFactory::class), app(SiteProvisioningService::class), app(BackupService::class));

    $task->refresh();
    expect($task->state)->toBe(PilotTaskState::ReadyForReview)
        ->and($task->pull_request_number)->toBe('42')
        ->and($task->commit_sha)->toBe('updated-sha')
        ->and($task->finding->fresh()->fixed_version)->toBe('11.2.1')
        ->and($provisioner->composerUpdates)->toBe([['drupal/core']])
        ->and($provider->createdBranches)->toBe([$task->branch])
        ->and($site->environments()->where('slug', 'security-' . $task->id)->exists())->toBeTrue()
        ->and($task->validations()->where('type', 'code_changes')->where('status', 'passed')->whereNotNull('reference_url')->exists())->toBeTrue()
        ->and($task->validations()->where('type', 'config_changes')->where('status', 'passed')->exists())->toBeTrue()
        ->and($task->validations()->where('type', 'production_data_sync')->where('status', 'passed')->exists())->toBeTrue()
        ->and($task->validations()->where('type', 'composer_audit_resolved')->where('status', 'passed')->exists())->toBeTrue();
    Queue::assertNotPushed(EnsureTenantCertificatesJob::class);
    expect($task->environment->status)->toBe('paused');
    Notification::assertSentTo($user, PilotSecurityReadyNotification::class);
});

test('security update review shows github links code diff and config change evidence', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->create([
        'user_id' => $user->id,
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/site.git',
        'git_default_branch' => 'main',
    ]);
    $task = pilotSecurityTask($site);
    $task->update([
        'pull_request_number' => '42',
        'pull_request_url' => 'https://github.com/acme/site/pull/42',
    ]);
    $task->validations()->create([
        'type' => 'code_changes',
        'status' => 'passed',
        'output' => " composer.lock | 8 +++++---\n\nChanged files:\nM\tcomposer.lock",
        'reference_url' => 'https://github.com/acme/site/compare/main...pilot/security/drupal-core-sa-core-2026-001',
    ]);
    $task->validations()->create([
        'type' => 'config_changes',
        'status' => 'needs_review',
        'output' => "Drupal configuration changes detected:\nsystem.site (Different)",
    ]);

    $this->actingAs($user)
        ->get(route('security-updates.show', [$site->slug, $task]))
        ->assertOk()
        ->assertSee('Review pull request')
        ->assertSee('https://github.com/acme/site/pull/42')
        ->assertSee('Code changes')
        ->assertSee('composer.lock')
        ->assertSee('Drupal config changes')
        ->assertSee('system.site (Different)');
});

test('config changes introduced during validation are recorded for review', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider(review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42'])));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(configStatusOutput: json_encode([
        ['name' => 'system.site', 'state' => 'Different'],
    ])));

    app(PreparePilotSecurityUpdateJob::class, ['taskId' => $task->id])->handle(app(RepositoryProviderFactory::class), app(SiteProvisioningService::class), app(BackupService::class));

    expect($task->validations()->where('type', 'config_changes')->where('status', 'needs_review')->exists())->toBeTrue()
        ->and($task->validations()->where('type', 'config_changes')->first()?->output)->toContain('system.site (Different)');
});

test('preparation waits when required repository CI is pending', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider(checks: [[
        'name' => 'tests',
        'status' => 'in_progress',
        'conclusion' => null,
        'required' => true,
        'url' => 'https://github.com/acme/site/actions/runs/1',
    ]])));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner());

    app(PreparePilotSecurityUpdateJob::class, ['taskId' => $task->id])->handle(app(RepositoryProviderFactory::class), app(SiteProvisioningService::class), app(BackupService::class));

    expect($task->refresh()->state)->toBe(PilotTaskState::CiPending)
        ->and($task->ci_status)->toBe('pending')
        ->and($task->environment->status)->toBe('paused')
        ->and($task->validations()->where('type', 'repository_ci')->where('status', 'pending')->exists())->toBeTrue();
    Notification::assertNothingSent();
});

test('failed environment builds become needs review after bounded repair attempts', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(environmentBuilds: false));

    foreach (range(1, PilotTask::MAX_REPAIR_ATTEMPTS) as $attempt) {
        try {
            app(PreparePilotSecurityUpdateJob::class, ['taskId' => $task->id])->handle(app(RepositoryProviderFactory::class), app(SiteProvisioningService::class), app(BackupService::class));
        } catch (RuntimeException) {
            expect($attempt)->toBeLessThan(PilotTask::MAX_REPAIR_ATTEMPTS);
        }
    }

    expect($task->refresh()->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->repair_attempts)->toBe(PilotTask::MAX_REPAIR_ATTEMPTS)
        ->and($task->environment->status)->toBe('paused');
    Notification::assertSentTo($user, PilotSecurityNeedsReviewNotification::class);
});

function pilotSecurityTask(Site $site): PilotTask
{
    $audit = $site->securityAudits()->create([
        'status' => 'findings_detected',
        'started_at' => now(),
        'completed_at' => now(),
    ]);
    $finding = SecurityFinding::create([
        'site_id' => $site->id,
        'security_audit_id' => $audit->id,
        'package' => 'drupal/core',
        'advisory_id' => 'SA-CORE-2026-001',
        'title' => 'Drupal core security update',
        'severity' => 'high',
        'installed_version' => '11.2.0',
        'status' => 'actionable',
        'detected_at' => now(),
    ]);

    return PilotTask::create([
        'site_id' => $site->id,
        'type' => 'security_update',
        'security_finding_id' => $finding->id,
        'state' => PilotTaskState::Detected,
        'branch' => PilotSecurityService::branchName($finding->package, $finding->advisory_id),
    ]);
}

function fakeProviderFactory(RepositoryProvider $provider): RepositoryProviderFactory
{
    return new class($provider) extends RepositoryProviderFactory
    {
        public function __construct(private readonly RepositoryProvider $provider) {}

        public function for(Site $site): RepositoryProvider
        {
            return $this->provider;
        }
    };
}

function fakeRepositoryProvider(array $checks = [], ?array $review = null): RepositoryProvider
{
    return new class($checks, $review) implements RepositoryProvider
    {
        public array $createdBranches = [];

        public function __construct(private readonly array $checks, private readonly ?array $review) {}

        public function name(): string
        {
            return 'fake';
        }

        public function branchExists(Site $site, string $branch): bool
        {
            return in_array($branch, $this->createdBranches, true);
        }

        public function createBranch(Site $site, string $branch, string $from): void
        {
            if (! $this->branchExists($site, $branch)) {
                $this->createdBranches[] = $branch;
            }
        }

        public function openReview(PilotTask $task): ?array
        {
            return $this->review;
        }

        public function checks(PilotTask $task): array
        {
            return $this->checks;
        }
    };
}

function fakePilotProvisioner(bool $environmentBuilds = true, string $configStatusOutput = '[]'): SiteProvisioningService
{
    return new class($environmentBuilds, $configStatusOutput) extends App\Services\MockSiteProvisioningService
    {
        public array $composerUpdates = [];

        public function __construct(private readonly bool $environmentBuilds, private readonly string $configStatusOutput) {}

        public function createEnvironment(Site $site, Environment $env): bool
        {
            if (! $this->environmentBuilds) {
                $env->update(['status' => 'failed', 'health_message' => 'Build container failed.']);

                return false;
            }

            $env->update(['status' => 'active', 'health_ok' => true]);

            return true;
        }

        public function runComposerUpdate(Environment $env, array $packages): array
        {
            $this->composerUpdates[] = $packages;

            return ['success' => true, 'output' => 'Updated ' . implode(', ', $packages), 'exit_code' => 0];
        }

        public function runBuildCommand(Environment $env, string $command): array
        {
            if (str_starts_with($command, 'composer show')) {
                return ['success' => true, 'output' => json_encode(['versions' => ['11.2.1']]), 'exit_code' => 0];
            }

            if (str_starts_with($command, 'composer audit')) {
                return ['success' => true, 'output' => json_encode(['advisories' => []]), 'exit_code' => 0];
            }

            if (str_starts_with($command, 'vendor/bin/drush config:status')) {
                return ['success' => true, 'output' => $this->configStatusOutput, 'exit_code' => 0];
            }

            return ['success' => true, 'output' => $command . ' passed.', 'exit_code' => 0];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            if ($args === ['branch', '--show-current']) {
                return ['success' => true, 'output' => $env->branch, 'exit_code' => 0];
            }

            if ($args === ['status', '--short']) {
                return ['success' => true, 'output' => " M composer.lock\n", 'exit_code' => 0];
            }

            if ($args === ['diff', '--cached', '--name-status']) {
                return ['success' => true, 'output' => "M\tcomposer.lock", 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'rev-parse') {
                return ['success' => true, 'output' => 'updated-sha', 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'diff' && ($args[1] ?? null) === '--stat') {
                return ['success' => true, 'output' => ' composer.lock | 8 +++++---', 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'diff' && ($args[1] ?? null) === '--name-status') {
                return ['success' => true, 'output' => "M\tcomposer.lock", 'exit_code' => 0];
            }

            return ['success' => true, 'output' => 'git ' . implode(' ', $args), 'exit_code' => 0];
        }
    };
}
