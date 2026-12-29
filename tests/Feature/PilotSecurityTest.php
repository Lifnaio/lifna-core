<?php

use App\Enums\PilotTaskState;
use App\Jobs\DiscardPilotEnvironmentJob;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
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

    runPilotPreparation($task);
    expect($task->refresh()->state)->toBe(PilotTaskState::CiPending)
        ->and($task->pull_request_number)->toBe('42');
    Notification::assertNothingSent();

    $this->travel(6)->minutes();
    runPilotPreparation($task);

    $task->refresh();
    expect($task->state)->toBe(PilotTaskState::ReadyForReview)
        ->and($task->ci_status)->toBe('not_configured')
        ->and($task->pull_request_number)->toBe('42')
        ->and($task->commit_sha)->toBe('updated-sha')
        ->and($task->finding->fresh()->fixed_version)->toBe('11.2.1')
        ->and($provisioner->composerUpdates)->toBe([['drupal/core', 'drupal/core-*']])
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

test('pilot prepares a run for a pod-hosted site, copying production through a pod backup', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $pod = App\Models\Server::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main', 'server_id' => $pod->id, 'server_path' => null]);
    $task = pilotSecurityTask($site);
    $provider = fakeRepositoryProvider(review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42']);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory($provider));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner());
    $snapshot = $site->backups()->create([
        'environment_id' => $production->id, 'type' => 'pre_sync', 'status' => 'complete', 'storage_disk' => 's3',
        'offsite_paths' => ['db' => 'db.enc', 'files' => 'files.enc'], 'archive_checksums' => ['db' => str_repeat('a', 64), 'files' => str_repeat('b', 64)],
    ]);
    $backups = Mockery::mock(BackupService::class);
    $backups->shouldReceive('createPreSyncBackup')->andReturn($snapshot);
    $backups->shouldReceive('discardBackup')->once()->with(Mockery::on(fn ($backup): bool => $backup->is($snapshot)));
    app()->instance(BackupService::class, $backups);
    $pods = Mockery::mock(App\Services\PodBackupService::class);
    $pods->shouldReceive('handles')->andReturnTrue();
    $pods->shouldReceive('restore')->once()->withArgs(fn ($backup, $target, $sanitisedAfter): bool => $backup->is($snapshot) && $target->slug === 'security-' . $task->id && $sanitisedAfter === true);
    app()->instance(App\Services\PodBackupService::class, $pods);

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::CiPending)
        ->and($task->validations()->where('type', 'production_data_sync')->where('status', 'passed')->exists())->toBeTrue();
});

test('a run stops at once, keeping its code changes, when production cannot be backed up', function (string $reason, PilotTaskState $state, int $attempts): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $provider = fakeRepositoryProvider(review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42']);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory($provider));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner());
    $snapshot = $site->backups()->create([
        'environment_id' => $production->id, 'type' => 'pre_sync', 'status' => 'failed', 'storage_disk' => 's3',
        'notes' => 'cut short', 'failure_reason' => $reason,
    ]);
    $backups = Mockery::mock(BackupService::class);
    $backups->shouldReceive('createPreSyncBackup')->once()->andReturn($snapshot);
    app()->instance(BackupService::class, $backups);

    try {
        runPilotPreparation($task);
        $threw = false;
    } catch (RuntimeException) {
        $threw = true;
    }

    $lasting = $state === PilotTaskState::NeedsReview;
    expect($threw)->toBe(! $lasting)
        ->and($task->refresh()->state)->toBe($state)
        ->and($task->repair_attempts)->toBe($attempts)
        ->and($task->pull_request_number)->toBeNull()
        ->and($task->events()->latest('id')->first()->message)->toContain($reason)
        ->and($task->validations()->where('type', 'code_changes')->exists())->toBe($lasting);
    $lasting
        ? Notification::assertSentTo($user, PilotSecurityNeedsReviewNotification::class)
        : Notification::assertNothingSent();
})->with([
    'no database' => ['The Pod could not take the backup: this environment has no MariaDB database yet; finish the Drupal installer first', PilotTaskState::NeedsReview, PilotTask::MAX_REPAIR_ATTEMPTS],
    'backups not configured' => ['Backups on Pods need LIFNA_BACKUPS_ENABLED=true.', PilotTaskState::NeedsReview, PilotTask::MAX_REPAIR_ATTEMPTS],
    'a passing fault is retried' => ['The Pod did not finish environment.backup in time.', PilotTaskState::Failed, 1],
]);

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

function runPilotPreparation(PilotTask $task): void
{
    app(PreparePilotSecurityUpdateJob::class, ['taskId' => $task->id])->handle(app(RepositoryProviderFactory::class), app(SiteProvisioningService::class), app(BackupService::class));
}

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

function fakeRepositoryProvider(array $checks = [], ?array $review = null, string $name = 'fake'): RepositoryProvider
{
    return new class($checks, $review, $name) implements RepositoryProvider
    {
        public array $createdBranches = [];

        public function __construct(public array $checks, private readonly ?array $review, private readonly string $name) {}

        public function name(): string
        {
            return $this->name;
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

function fakePilotProvisioner(bool $environmentBuilds = true, string $configStatusOutput = '[]', bool $alreadyCommitted = false, ?array $audit = null, array $configSnapshotSequence = [], bool $updbSucceeds = true, string $updateStatusOutput = '[success] No database updates required.', ?array $show = null, array $auditSequence = [], array $showSequence = [], bool $majorUpdateSucceeds = true, array $composerJson = ['require' => []], string $dependsOutput = '', string $buildFailure = 'Build container failed.', string $whyNotOutput = 'drupal/symfony_mailer 1.6.0 requires phpmailer/phpmailer (^6.9)'): SiteProvisioningService
{
    return new class($environmentBuilds, $configStatusOutput, $alreadyCommitted, $audit, $configSnapshotSequence, $updbSucceeds, $updateStatusOutput, $show, $auditSequence, $showSequence, $majorUpdateSucceeds, $composerJson, $dependsOutput, $buildFailure, $whyNotOutput) extends App\Services\MockSiteProvisioningService
    {
        public array $composerUpdates = [];

        public array $constraintUpdates = [];

        public array $gitCommands = [];

        public array $buildCommands = [];

        public function __construct(private readonly bool $environmentBuilds, private readonly string $configStatusOutput, private readonly bool $alreadyCommitted, private readonly ?array $audit, private array $configSnapshotSequence, private readonly bool $updbSucceeds, private readonly string $updateStatusOutput, private readonly ?array $show, private array $auditSequence, private array $showSequence, private readonly bool $majorUpdateSucceeds, private readonly array $composerJson, private readonly string $dependsOutput, private readonly string $buildFailure, private readonly string $whyNotOutput) {}

        public function runDrushCommand(Environment $env, string $command): array
        {
            if ($command === 'updb -y' && ! $this->updbSucceeds) {
                return ['success' => false, 'output' => 'Update failed: system_post_update_example', 'exit_code' => 1];
            }

            return parent::runDrushCommand($env, $command);
        }

        public function runComposerAudit(Environment $env): array
        {
            if ($this->auditSequence !== []) {
                return array_shift($this->auditSequence);
            }

            return $this->audit ?? ['success' => true, 'output' => '{"advisories":[]}', 'exit_code' => 0, 'error_output' => ''];
        }

        public function createEnvironment(Site $site, Environment $env): bool
        {
            if (! $this->environmentBuilds) {
                $env->update(['status' => 'failed', 'health_message' => $this->buildFailure]);

                return false;
            }

            $env->update(['status' => 'active', 'health_ok' => true]);

            return true;
        }

        public function runComposerUpdate(Environment $env, array $packages): array
        {
            $this->composerUpdates[] = $packages;
            if (! $this->majorUpdateSucceeds && $this->constraintUpdates !== []) {
                return ['success' => false, 'output' => 'Your requirements could not be resolved to an installable set of packages.', 'exit_code' => 2];
            }

            return ['success' => true, 'output' => 'Updated ' . implode(', ', $packages), 'exit_code' => 0];
        }

        public function runBuildCommand(Environment $env, string $command): array
        {
            $this->buildCommands[] = $command;
            if (str_starts_with($command, 'vendor/bin/drush updatedb:status')) {
                return ['success' => true, 'output' => $this->updateStatusOutput, 'exit_code' => 0];
            }

            if (str_contains($command, 'FROM {config}')) {
                $snapshot = $this->configSnapshotSequence !== [] ? array_shift($this->configSnapshotSequence) : ['system.site' => 'name: Site'];
                if (is_array($snapshot)) {
                    $snapshot = collect($snapshot)->map(fn (string $content, string $name): string => sha1($content) . "  {$name}")->implode("\n");
                }

                return ['success' => $snapshot !== '', 'output' => $snapshot, 'exit_code' => $snapshot !== '' ? 0 : 1];
            }

            if (str_starts_with($command, 'composer show') && $this->showSequence !== []) {
                $show = count($this->showSequence) > 1 ? array_shift($this->showSequence) : $this->showSequence[0];

                return ['success' => true, 'output' => json_encode($show), 'exit_code' => 0];
            }

            if (str_starts_with($command, 'composer show')) {
                return ['success' => true, 'output' => json_encode($this->show ?? ['versions' => ['11.2.1']]), 'exit_code' => 0];
            }

            if ($command === 'cat composer.json') {
                return ['success' => true, 'output' => json_encode($this->composerJson), 'exit_code' => 0];
            }

            if (str_starts_with($command, 'composer depends')) {
                return ['success' => true, 'output' => $this->dependsOutput, 'exit_code' => 0];
            }

            if (str_starts_with($command, 'composer why-not')) {
                return ['success' => false, 'output' => $this->whyNotOutput, 'exit_code' => 1];
            }

            if (str_starts_with($command, 'vendor/bin/drush config:status')) {
                return ['success' => true, 'output' => $this->configStatusOutput, 'exit_code' => 0];
            }

            return ['success' => true, 'output' => $command . ' passed.', 'exit_code' => 0];
        }

        public function updateComposerConstraints(Environment $env, array $packageVersions): array
        {
            $this->constraintUpdates[] = $packageVersions;

            return ['success' => true, 'output' => './composer.json has been updated', 'exit_code' => 0];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;
            if ($args === ['branch', '--show-current']) {
                return ['success' => true, 'output' => $env->branch, 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'status') {
                return ['success' => true, 'output' => $this->alreadyCommitted ? '' : " M composer.lock\n", 'exit_code' => 0];
            }

            if ($args === ['diff', '--cached', '--name-status']) {
                return ['success' => true, 'output' => "M\tcomposer.lock", 'exit_code' => 0];
            }

            if ($args === ['diff', '--cached', '--name-only']) {
                return ['success' => true, 'output' => 'config/sync/system.performance.yml', 'exit_code' => 0];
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

function noisyAuditProvisioner(array $report, int $exitCode = 1): SiteProvisioningService
{
    return new class($report, $exitCode) extends App\Services\MockSiteProvisioningService
    {
        public function __construct(private readonly array $report, private readonly int $exitCode) {}

        public function runComposerAudit(Environment $env): array
        {
            return ['success' => true, 'output' => json_encode($this->report), 'exit_code' => $this->exitCode, 'error_output' => 'Warning: The lock file is not up to date with the latest changes in composer.json.'];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            return ['success' => true, 'output' => str_repeat('c', 40), 'exit_code' => 0];
        }
    };
}

function passwordAdvisoryReport(): array
{
    return ['advisories' => ['drupal/core' => [[
        'advisoryId' => 'SA-CORE-2026-001',
        'title' => 'Drupal core - Access bypass via password reset token',
        'affectedVersions' => '<11.2.1',
    ]]]];
}

test('nightly audit records advisories when composer exits non-zero and writes warnings', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    app()->instance(SiteProvisioningService::class, noisyAuditProvisioner(passwordAdvisoryReport()));

    (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), app(SiteProvisioningService::class));

    $audit = $site->securityAudits()->latest('id')->firstOrFail();
    expect($audit->status)->toBe('findings_detected')
        ->and($site->securityFindings()->first()?->title)->toContain('password reset token')
        ->and($site->pilotTasks()->count())->toBe(1);
    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, 1);
});

test('nightly audit records a failure when composer does not produce a report', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    app()->instance(SiteProvisioningService::class, new class extends App\Services\MockSiteProvisioningService
    {
        public function runComposerAudit(Environment $env): array
        {
            return ['success' => false, 'output' => '', 'exit_code' => 125, 'error_output' => 'Error: No such container'];
        }
    });

    (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), app(SiteProvisioningService::class));

    $audit = $site->securityAudits()->latest('id')->firstOrFail();
    expect($audit->status)->toBe('failed')
        ->and($audit->failure)->toContain('No such container');
    Queue::assertNothingPushed();
});

test('an audit on a host that cannot run it ends as failed instead of hanging', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    app()->instance(SiteProvisioningService::class, new class extends App\Services\MockSiteProvisioningService
    {
        public function runGitCommand(Environment $env, array $args): array
        {
            throw new App\Exceptions\ServerExecutionUnavailableException('Git is not available for environments on Pods yet.');
        }
    });

    (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), app(SiteProvisioningService::class));

    $audit = $site->securityAudits()->latest('id')->firstOrFail();
    expect($audit->status)->toBe('failed')
        ->and($audit->failure)->toBe('Git is not available for environments on Pods yet.');
});

test('nightly audit does not start a new run for a fix already on the default branch', function (bool $stillOnMain): void {
    Queue::fake();
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    app()->instance(SiteProvisioningService::class, noisyAuditProvisioner(passwordAdvisoryReport()));
    Http::fake([
        'api.github.com/repos/acme/site/commits/main' => Http::response(['sha' => str_repeat('a', 40)]),
        'api.github.com/repos/acme/site/contents/composer.lock*' => Http::response(['encoding' => 'base64', 'content' => base64_encode('{"packages":[],"packages-dev":[]}')]),
    ]);
    $mainReport = $stillOnMain ? passwordAdvisoryReport() : ['advisories' => []];
    Process::fake(['*' => Process::result(output: json_encode($mainReport), exitCode: $stillOnMain ? 1 : 0)]);

    (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), app(SiteProvisioningService::class));

    expect($site->securityAudits()->latest('id')->first()?->status)->toBe('findings_detected')
        ->and($site->pilotTasks()->count())->toBe($stillOnMain ? 1 : 0)
        ->and($site->pilotEvents()->where('type', 'fixed_on_default_branch')->exists())->toBe(! $stillOnMain);
})->with(['fixed on main, awaiting deploy' => [false], 'still vulnerable on main' => [true]]);

test('preparation waits for pull request CI before merging', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class, DiscardPilotEnvironmentJob::class]);
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $provider = fakeRepositoryProvider(
        checks: [['name' => 'push-lint', 'status' => 'completed', 'conclusion' => 'success', 'required' => true, 'url' => null]],
        review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42'],
        name: 'github',
    );
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory($provider));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner());
    Http::fake(['api.github.com/repos/acme/site/pulls/42/merge' => Http::response(['merged' => true])]);

    runPilotPreparation($task);
    expect($task->refresh()->state)->toBe(PilotTaskState::CiPending);
    Http::assertNothingSent();

    $provider->checks[] = ['name' => 'pr-tests', 'status' => 'in_progress', 'conclusion' => null, 'required' => true, 'url' => null];
    runPilotPreparation($task);
    expect($task->refresh()->state)->toBe(PilotTaskState::CiPending);
    Http::assertNothingSent();

    $provider->checks[1] = ['name' => 'pr-tests', 'status' => 'completed', 'conclusion' => 'success', 'required' => true, 'url' => null];
    runPilotPreparation($task);
    expect($task->refresh()->state)->toBe(PilotTaskState::Resolved)
        ->and($task->ci_status)->toBe('passed');
    Http::assertSent(fn ($request): bool => $request->method() === 'PUT' && str_ends_with((string) $request->url(), '/pulls/42/merge'));
    Queue::assertPushedOn('provisioning', DiscardPilotEnvironmentJob::class, fn (DiscardPilotEnvironmentJob $job): bool => $job->taskId === $task->id);
});

test('a blocked auto-merge leaves the PR ready for review and notifies the owner', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider(
        checks: [['name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'required' => true, 'url' => null]],
        review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42'],
        name: 'github',
    )));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner());
    Http::fake(['api.github.com/repos/acme/site/pulls/42/merge' => Http::response(['message' => 'At least 1 approving review is required'], 405)]);

    runPilotPreparation($task);
    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::ReadyForReview)
        ->and($task->repair_attempts)->toBe(0)
        ->and($task->events()->where('type', 'auto_merge_failed')->first()?->message)->toContain('approving review');
    Notification::assertSentTo($user, PilotSecurityReadyNotification::class);
});

test('failed repository CI goes straight to needs review without rebuilding', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider(checks: [
        ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'required' => true, 'url' => null],
        ['name' => 'optional-docs', 'status' => 'completed', 'conclusion' => 'skipped', 'required' => true, 'url' => null],
    ])));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner());

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->repair_attempts)->toBe(PilotTask::MAX_REPAIR_ATTEMPTS)
        ->and($task->validations()->where('type', 'repository_ci')->where('name', 'optional-docs')->value('status'))->toBe('passed');
    Notification::assertSentTo($user, PilotSecurityNeedsReviewNotification::class);
});

test('a retry after the update was committed continues instead of failing on a clean tree', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $task->update(['state' => PilotTaskState::Failed, 'repair_attempts' => 1]);
    $provisioner = fakePilotProvisioner(alreadyCommitted: true);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, $provisioner);

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::ReadyForReview)
        ->and(collect($provisioner->gitCommands)->contains(fn (array $args): bool => $args[0] === 'commit'))->toBeFalse()
        ->and(collect($provisioner->gitCommands)->contains(fn (array $args): bool => $args === ['push', 'origin', $task->branch]))->toBeTrue();
});

test('an update that composer cannot apply needs review instead of retrying', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(audit: [
        'success' => true, 'output' => json_encode(passwordAdvisoryReport()), 'exit_code' => 1, 'error_output' => '',
    ]));

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->events()->where('status', 'needs_review')->first()?->message)->toContain('version constraint');
});

test('waiting on CI is bounded by time rather than by queue attempts', function (): void {
    $job = new PreparePilotSecurityUpdateJob(1);

    expect(property_exists($job, 'tries'))->toBeFalse()
        ->and($job->maxExceptions)->toBe(PilotTask::MAX_REPAIR_ATTEMPTS)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addHours(6)->getTimestamp());
});

test('config changed by database updates is exported into the PR and blocks auto-merge', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $before = ['system.site' => 'name: Prod', 'system.performance' => 'cache: 0', 'webform.settings' => 'drifted: prod'];
    $provisioner = fakePilotProvisioner(
        configStatusOutput: json_encode(['webform.settings' => ['name' => 'webform.settings', 'state' => 'Different']]),
        configSnapshotSequence: [$before, [...$before, 'system.performance' => 'cache: 1', 'webform.settings' => "drifted: prod\nnew_key: true", 'webform.webform.contact' => 'id: contact']],
    );
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider(
        checks: [['name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'required' => true, 'url' => null]],
        review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42'],
        name: 'github',
    )));
    app()->instance(SiteProvisioningService::class, $provisioner);
    Http::fake();

    runPilotPreparation($task);
    runPilotPreparation($task);

    $export = collect($provisioner->buildCommands)->first(fn (string $command): bool => str_contains($command, 'cp "$dest/'));
    expect($export)->toContain("'system.performance'")
        ->and($export)->toContain("'webform.settings'")
        ->and($export)->toContain("'webform.webform.contact'")
        ->and($export)->not->toContain("'system.site'")
        ->and(collect($provisioner->gitCommands)->contains(fn (array $args): bool => $args[0] === 'commit' && str_contains((string) $args[2], 'Export config')))->toBeTrue()
        ->and($task->refresh()->state)->toBe(PilotTaskState::ReadyForReview)
        ->and($task->validations()->where('type', 'config_export')->value('status'))->toBe('needs_review')
        ->and($task->events()->where('type', 'auto_merge_skipped')->exists())->toBeTrue();
    Http::assertNothingSent();
    Notification::assertSentTo($user, PilotSecurityReadyNotification::class);
});

test('config untouched by database updates is not exported even when production has drifted', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $snapshot = ['system.site' => 'name: Prod', 'webform.settings' => 'drifted: prod'];
    $provisioner = fakePilotProvisioner(
        configStatusOutput: json_encode(['webform.settings' => ['name' => 'webform.settings', 'state' => 'Different']]),
        configSnapshotSequence: [$snapshot, $snapshot],
    );
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider(name: 'github')));
    app()->instance(SiteProvisioningService::class, $provisioner);
    Http::fake();

    runPilotPreparation($task);

    expect(collect($provisioner->buildCommands)->contains(fn (string $command): bool => str_contains($command, 'cp "$dest/')))->toBeFalse()
        ->and($task->refresh()->validations()->where('type', 'config_export')->value('status'))->toBe('passed');
});

test('a config snapshot that fails says why instead of an empty message', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(configSnapshotSequence: ['']));

    try {
        runPilotPreparation($task);
    } catch (RuntimeException) {
    }

    expect($task->refresh()->events()->latest('id')->value('message'))->toContain('Could not read Drupal config: drush exited with code 1 and no output.');
});

test('a composer patch that no longer applies needs review straight away with the patch named', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(environmentBuilds: false, buildFailure: "Container lifna-settle-security-1 did not become healthy. Recent container logs:\nIn Patches.php line 331:\nCannot apply patch 3267366 - Add customer-facing order comments (https://gi\nt.drupalcode.org/project/commerce/-/merge_requests/637.diff)!\n- Removing drupal/commerce (3.3.14)"));

    runPilotPreparation($task);

    $message = (string) $task->refresh()->events()->latest('id')->value('message');
    expect($task->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->repair_attempts)->toBe(PilotTask::MAX_REPAIR_ATTEMPTS)
        ->and($message)->toContain('3267366 - Add customer-facing order comments')
        ->and($message)->toContain('https://git.drupalcode.org/project/commerce/-/merge_requests/637.diff');
});

test('failed or still-pending database updates need review', function (bool $updbSucceeds, string $updateStatus): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(updbSucceeds: $updbSucceeds, updateStatusOutput: $updateStatus));

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->repair_attempts)->toBe(PilotTask::MAX_REPAIR_ATTEMPTS);
})->with([
    'updb fails' => [false, '[success] No database updates required.'],
    'updates still pending' => [true, json_encode(['system-update' => ['module' => 'system', 'update_id' => '11201', 'type' => 'hook_update_n']])],
]);

test('advisories with long affected version ranges are recorded', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $ranges = collect(range(2, 8))->flatMap(fn (int $major): array => collect(range(0, 4))->map(fn (int $minor): string => ">={$major}.{$minor}.0,<{$major}." . ($minor + 1) . '.0')->all())->implode('|');
    expect(strlen($ranges))->toBeGreaterThan(255)
        ->and(Illuminate\Support\Facades\Schema::getColumnType('security_findings', 'affected_versions'))->toBe('text')
        ->and(Illuminate\Support\Facades\Schema::getColumnType('security_findings', 'title'))->toBe('text')
        ->and(Illuminate\Support\Facades\Schema::getColumnType('pilot_events', 'message'))->toBe('text');

    $audit = app(PilotSecurityService::class)->recordAudit($site, 'abc', ['advisories' => ['symfony/http-kernel' => [[
        'advisoryId' => 'PKSA-k1tg-4k6j-w4xf',
        'title' => str_repeat('Inline fragments let untrusted forwarded headers change URLs. ', 6),
        'affectedVersions' => $ranges,
    ]]]]);

    expect($audit->status)->toBe('findings_detected')
        ->and($site->securityFindings()->first()?->affected_versions)->toBe($ranges)
        ->and($site->pilotTasks()->count())->toBe(1);
});

test('long Pilot event messages are kept', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);

    $task->transitionTo(PilotTaskState::NeedsReview, 'drush updb failed: ' . str_repeat('x', 3000));

    expect(mb_strlen((string) $task->events()->latest('id')->value('message')))->toBeGreaterThan(3000);
});

test('long text column migrations roll back and migrate again', function (): void {
    foreach (['2026_12_08_180100_widen_pilot_event_message.php', '2026_12_08_180000_widen_security_finding_text_columns.php'] as $file) {
        (require database_path('migrations/' . $file))->down();
    }
    expect(Illuminate\Support\Facades\Schema::getColumnType('security_findings', 'affected_versions'))->toBe('varchar');
    foreach (['2026_12_08_180000_widen_security_finding_text_columns.php', '2026_12_08_180100_widen_pilot_event_message.php'] as $file) {
        (require database_path('migrations/' . $file))->up();
    }
    expect(Illuminate\Support\Facades\Schema::getColumnType('pilot_events', 'message'))->toBe('text');
});

test('run page shows stage progress and polls while the run is active', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->create(['user_id' => $user->id]);
    $task = pilotSecurityTask($site);
    $task->transitionTo(PilotTaskState::Planning, 'Pilot selected a targeted Composer update.');
    $task->transitionTo(PilotTaskState::BranchCreated, 'Pilot security branch created.');
    $task->transitionTo(PilotTaskState::UpdateApplied, 'Targeted dependency update started.');

    $progress = collect($task->refresh()->progress())->pluck('status', 'key')->all();
    expect($progress)->toBe(['queued' => 'done', 'branch' => 'done', 'preview' => 'current', 'validation' => 'pending', 'ci' => 'pending', 'done' => 'pending']);

    $this->actingAs($user)->get(route('security-updates.show', [$site->slug, $task]))
        ->assertOk()
        ->assertSee('Updating packages and copying production data')
        ->assertSee('Targeted dependency update started.')
        ->assertSee('data-pilot-progress', false)
        ->assertSee('Update not applied yet')
        ->assertDontSee('Unknown version');

    $this->actingAs($user)->getJson(route('security-updates.show', [$site->slug, $task]))
        ->assertOk()
        ->assertJson(['state' => 'update_applied', 'in_progress' => true, 'latest_event' => ['message' => 'Targeted dependency update started.']]);
});

test('stopped runs mark the stage they reached', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $task->transitionTo(PilotTaskState::Planning, 'Planning.');
    $task->transitionTo(PilotTaskState::NeedsReview, 'Build failed.');

    $progress = collect($task->refresh()->progress())->pluck('status', 'key')->all();

    expect($progress['branch'])->toBe('stopped')
        ->and($progress['preview'])->toBe('pending')
        ->and($task->isInProgress())->toBeFalse()
        ->and($task->toArray()['state'])->toBe(PilotTaskState::NeedsReview);
});

function pilotSecurityOwner(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    return [$user, Site::factory()->create(['user_id' => $user->id])];
}

test('run titles summarise packages and severity, most severe first', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    foreach ([['twig/twig', 'critical'], ['symfony/routing', 'moderate'], ['drupal/coffee', null], ['symfony/routing', 'medium']] as $index => [$package, $severity]) {
        $task->findings()->attach(SecurityFinding::create([
            'site_id' => $site->id, 'security_audit_id' => $task->finding->security_audit_id, 'package' => $package, 'advisory_id' => "ADV-{$index}", 'severity' => $severity,
            'status' => 'actionable', 'detected_at' => now(),
        ]));
    }
    $task->refresh();

    expect($task->packageSummary())->toBe('twig/twig + 2 more')
        ->and($task->severityCounts())->toBe(['critical' => 1, 'medium' => 2, 'unrated' => 1]);
});

test('security page highlights the open run and collapses closed runs into history', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $open = pilotSecurityTask($site);
    $open->transitionTo(PilotTaskState::Planning, 'Pilot selected a targeted Composer update.');
    $closed = PilotTask::create(['site_id' => $site->id, 'type' => 'security_update']);
    $closed->findings()->attach($open->security_finding_id);
    $closed->transitionTo(PilotTaskState::Cancelled, 'Cancelled by reconciliation.');

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('data-pilot-status="updating"', false)
        ->assertSee('Update in progress')
        ->assertSee('data-pilot-open-run="' . $open->id . '"', false)
        ->assertDontSee('data-pilot-open-run="' . $closed->id . '"', false)
        ->assertSee('data-pilot-history', false)
        ->assertSee('1 resolved, cancelled or superseded run')
        ->assertSee('data-poll-url', false);
});

test('security page status reflects review, attention and secure states', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $page = fn () => $this->actingAs($user)->get(route('security-updates.index', $site->slug));

    $page()->assertSee('data-pilot-status="unknown"', false);

    app(PilotSecurityService::class)->recordAudit($site, 'abc', ['advisories' => []]);
    $page()->assertSee('data-pilot-status="secure"', false)->assertSee('No known vulnerabilities')->assertDontSee('data-poll-url', false);

    $task = pilotSecurityTask($site);
    $task->update(['state' => PilotTaskState::ReadyForReview]);
    $page()->assertSee('data-pilot-status="review"', false)->assertSee('View run #' . $task->id);

    $task->update(['state' => PilotTaskState::NeedsReview]);
    $page()->assertSee('data-pilot-status="attention"', false)->assertSee('An update is blocked')->assertDontSee('tested and ready');
});

test('a site Pilot has never audited explains what happens and offers the first audit', function (): void {
    [$user, $site] = pilotSecurityOwner();

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('data-pilot-status="unknown"', false)
        ->assertSee('data-pilot-first-audit', false)
        ->assertSee('Run first audit')
        ->assertDontSee('Run audit')
        ->assertSee('data-pilot-how-it-works', false)
        ->assertDontSee('Update runs');
});

test('a site with Pilot turned off can turn it on from the security page', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $site->update(['pilot_security_updates_enabled' => false]);

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertSee('data-pilot-status="disabled"', false)
        ->assertSee('data-pilot-enable', false)
        ->assertSee('Turn on security updates');

    $this->actingAs($user)->post(route('security-updates.settings', $site->slug), ['pilot_security_updates_enabled' => '1'])->assertRedirect();

    expect($site->refresh()->pilot_security_updates_enabled)->toBeTrue();
    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertSee('data-pilot-status="unknown"', false)
        ->assertDontSee('data-pilot-how-it-works', false)
        ->assertSee('Update runs');
});

test('running an audit shows it as pending until the audit finishes', function (): void {
    Queue::fake();
    [$user, $site] = pilotSecurityOwner();

    $this->actingAs($user)->post(route('security-updates.check', $site->slug))->assertSessionHas('success');
    Queue::assertPushed(SecurityUpdateCheckJob::class);

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertSee('data-pilot-status="auditing"', false)
        ->assertSee('data-pilot-audit-pending', false);
    $this->actingAs($user)->getJson(route('security-updates.index', $site->slug))->assertJson(['audit_pending' => true]);

    app(PilotSecurityService::class)->recordAudit($site, 'abc', ['advisories' => []]);

    $this->actingAs($user)->getJson(route('security-updates.index', $site->slug))->assertJson(['audit_pending' => false]);
    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertSee('Composer security audit completed: no known vulnerabilities.')
        ->assertDontSee('data-pilot-audit-pending', false);
});

test('audits explain when advisories are already handled by an open run', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $payload = ['advisories' => ['drupal/core' => [['advisoryId' => 'SA-CORE-2026-001', 'title' => 'Core']]]];

    app(PilotSecurityService::class)->recordAudit($site, 'abc', $payload);
    $task = $site->pilotTasks()->firstOrFail();
    app(PilotSecurityService::class)->recordAudit($site, 'abc', $payload);

    $covered = $site->pilotEvents()->where('type', 'advisories_already_covered')->firstOrFail();
    expect($covered->message)->toBe('A new audit found 1 advisory that this run already covers.')
        ->and($covered->pilot_task_id)->toBe($task->id)
        ->and($site->pilotEvents()->where('type', 'audit_completed')->latest('id')->value('message'))
        ->toBe("Composer security audit completed: 1 advisory (1 already in run #{$task->id}).");
});

test('long activity messages are truncated with expandable details and a run link', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);
    $task->transitionTo(PilotTaskState::NeedsReview, 'Targeted Composer update failed: ' . str_repeat('Problem 1 - root requires drupal/core ', 20) . 'END-OF-OUTPUT');

    $response = $this->actingAs($user)->get(route('security-updates.index', $site->slug))->assertOk()->assertSee('Show details');
    $html = $response->getContent();
    $feed = substr((string) $html, strpos((string) $html, 'data-pilot-event="task_state_changed"'));

    expect(substr_count($feed, 'END-OF-OUTPUT'))->toBe(1)
        ->and($feed)->toContain('data-lifna-log')
        ->and($feed)->toContain(route('security-updates.show', [$site->slug, $task->id]));
});

test('a core fix that needs a major upgrade says so', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $task->finding->update(['affected_versions' => '<11.2.9']);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(
        audit: ['success' => true, 'output' => json_encode(['advisories' => ['drupal/core' => [['advisoryId' => 'SA-CORE-2026-001']]]]), 'exit_code' => 1, 'error_output' => ''],
        show: ['versions' => ['10.6.4'], 'latest' => '11.3.1'],
    ));

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->events()->where('status', 'needs_review')->first()?->message)
        ->toContain('after updating to 10.6.4')
        ->toContain('major upgrade')
        ->toContain('11.x');
});

test('only dependency files are committed, never Lifna runtime files', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $provisioner = fakePilotProvisioner();
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, $provisioner);

    runPilotPreparation($task);

    $git = collect($provisioner->gitCommands);
    expect($git->first(fn (array $args): bool => $args[0] === 'status'))->toBe(['status', '--porcelain', '--', 'composer.json', 'composer.lock', 'patches.lock.json'])
        ->and($git->first(fn (array $args): bool => $args[0] === 'add'))->toBe(['add', '--', 'composer.lock'])
        ->and($git->contains(fn (array $args): bool => in_array('--all', $args, true) || in_array('-A', $args, true)))->toBeFalse()
        ->and(collect($provisioner->buildCommands)->first(fn (string $command): bool => str_contains($command, '.git/info/exclude')))
        ->toContain("'lifna.settings.php'")
        ->toContain("'/drush/drush.yml'");
});

test('owners can cancel an open Pilot run from the UI', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);
    $task->transitionTo(PilotTaskState::Planning, 'Planning.');

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertSee(route('security-updates.cancel', [$site->slug, $task]), false);
    $this->actingAs($user)->post(route('security-updates.cancel', [$site->slug, $task]))->assertSessionHas('success');

    expect($task->refresh()->state)->toBe(PilotTaskState::Cancelled)
        ->and($task->events()->latest('id')->value('message'))->toBe("Run cancelled by {$user->name}.");
    $this->actingAs($user)->post(route('security-updates.cancel', [$site->slug, $task]))->assertStatus(409);
});

test('rerunning a stopped Pilot run starts a fresh run for the same advisories', function (): void {
    Queue::fake();
    [$user, $site] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);
    // Grouped runs carry the audit that created them, as in production.
    $task->update(['security_audit_id' => $task->finding->security_audit_id]);
    $task->transitionTo(PilotTaskState::NeedsReview, 'Composer could not resolve.');

    $this->actingAs($user)->get(route('security-updates.show', [$site->slug, $task]))
        ->assertSee(route('security-updates.rerun', [$site->slug, $task]), false);
    $response = $this->actingAs($user)->post(route('security-updates.rerun', [$site->slug, $task]));

    $replacement = $site->pilotTasks()->whereKeyNot($task->id)->firstOrFail();
    $response->assertRedirect(route('security-updates.show', [$site->slug, $replacement]));
    expect($task->refresh()->state)->toBe(PilotTaskState::Superseded)
        ->and($replacement->state)->toBe(PilotTaskState::Detected)
        ->and($replacement->findings()->pluck('security_findings.id')->all())->toBe([$task->security_finding_id])
        ->and($replacement->branch)->not->toBe($task->branch)
        ->and($replacement->security_audit_id)->toBe($task->security_audit_id);
    Queue::assertPushed(PreparePilotSecurityUpdateJob::class, fn (PreparePilotSecurityUpdateJob $job): bool => $job->taskId === $replacement->id);
});

test('rerun is refused for active runs and advisories another run already covers', function (): void {
    Queue::fake();
    [$user, $site] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);
    $task->transitionTo(PilotTaskState::Planning, 'Planning.');

    $this->actingAs($user)->post(route('security-updates.rerun', [$site->slug, $task]))->assertStatus(409);

    $task->transitionTo(PilotTaskState::Cancelled, 'Cancelled.');
    $other = PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'branch' => 'pilot/security/other']);
    $other->findings()->attach($task->security_finding_id);

    $this->actingAs($user)->post(route('security-updates.rerun', [$site->slug, $task]))->assertStatus(409);
    expect($site->pilotTasks()->count())->toBe(2);
});

test('other customers cannot cancel or rerun a Pilot run', function (): void {
    [, $site] = pilotSecurityOwner();
    [$intruder] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);

    $this->actingAs($intruder)->post(route('security-updates.cancel', [$site->slug, $task]))->assertForbidden();
    $this->actingAs($intruder)->post(route('security-updates.rerun', [$site->slug, $task]))->assertForbidden();
    expect($task->refresh()->state)->toBe(PilotTaskState::Detected);
});

function phpmailerMajorUpgradeTask(Site $site): PilotTask
{
    $task = pilotSecurityTask($site);
    $task->finding->update(['package' => 'phpmailer/phpmailer', 'advisory_id' => 'PKSA-b33s-bn63-h4tb', 'installed_version' => '6.11.1', 'affected_versions' => '<7.4.0']);

    return $task;
}

function phpmailerAudit(bool $affected): array
{
    $advisories = $affected ? ['phpmailer/phpmailer' => [['advisoryId' => 'PKSA-b33s-bn63-h4tb']]] : [];

    return ['success' => true, 'output' => json_encode(['advisories' => $advisories]), 'exit_code' => $affected ? 1 : 0, 'error_output' => ''];
}

test('pilot upgrades to a new major when only that fixes the advisory and flags it for review', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = phpmailerMajorUpgradeTask($site);
    $provisioner = fakePilotProvisioner(
        auditSequence: [phpmailerAudit(true), phpmailerAudit(true), phpmailerAudit(false)],
        showSequence: [['versions' => ['6.12.0'], 'latest' => '7.4.1'], ['versions' => ['7.4.1'], 'latest' => '7.4.1']],
    );
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider(
        checks: [['name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'required' => true, 'url' => null]],
        review: ['number' => '42', 'url' => 'https://github.com/acme/site/pull/42'],
        name: 'github',
    )));
    app()->instance(SiteProvisioningService::class, $provisioner);
    Http::fake();

    runPilotPreparation($task);
    runPilotPreparation($task);

    expect($provisioner->constraintUpdates)->toBe([['phpmailer/phpmailer' => '^7.0']])
        ->and($provisioner->composerUpdates)->toBe([['phpmailer/phpmailer'], ['phpmailer/phpmailer']])
        ->and($task->refresh()->state)->toBe(PilotTaskState::ReadyForReview)
        ->and($task->majorUpgrades())->toBe(['phpmailer/phpmailer: 6.12.0 → 7.4.1 (composer.json constraint added as ^7.0)'])
        ->and($task->finding->refresh()->fixed_version)->toBe('7.4.1')
        ->and($task->events()->where('type', 'auto_merge_skipped')->value('message'))->toContain('major version upgrade');
    Http::assertNothingSent();
    Notification::assertSentTo($user, PilotSecurityReadyNotification::class, function (PilotSecurityReadyNotification $notification) use ($user): bool {
        $mail = $notification->toMail($user);

        return str_contains((string) $mail->subject, 'Major upgrade needs careful review')
            && str_contains((string) $mail->render(), 'phpmailer/phpmailer: 6.12.0 → 7.4.1');
    });

    $this->actingAs($user)->get(route('security-updates.show', [$site->slug, $task]))
        ->assertOk()
        ->assertSee('Major version upgrade: review carefully')
        ->assertSee('phpmailer/phpmailer: 6.12.0 → 7.4.1', false);
});

test('pilot moves to an older patched branch when the newest allowed release has no fix', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $task->finding->update(['package' => 'symfony/cache', 'advisory_id' => 'PKSA-6wjj-8sv4-42yp', 'installed_version' => '8.0.15']);
    $affected = ['success' => true, 'output' => json_encode(['advisories' => ['symfony/cache' => [[
        'advisoryId' => 'PKSA-6wjj-8sv4-42yp',
        'affectedVersions' => '>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=9.0.0,<9.0.3',
    ]]]]), 'exit_code' => 1, 'error_output' => ''];
    $clean = ['success' => true, 'output' => '{"advisories":[]}', 'exit_code' => 0, 'error_output' => ''];
    $provisioner = fakePilotProvisioner(
        auditSequence: [$affected, $affected, $affected, $affected, $clean],
        showSequence: [['versions' => ['8.0.15'], 'latest' => '8.0.15'], ['versions' => ['8.0.15'], 'latest' => '8.0.15'], ['versions' => ['7.4.27'], 'latest' => '8.0.15']],
    );
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, $provisioner);

    runPilotPreparation($task);

    expect($provisioner->composerUpdates)->toBe([['symfony/cache'], ['symfony/cache:~8.1.15'], ['symfony/cache:~7.4.27']])
        ->and($task->events()->where('type', 'fixed_branch')->value('message'))->toContain('symfony/cache: 8.0.15 → 7.4.27')
        ->and($task->refresh()->state)->not->toBe(PilotTaskState::NeedsReview);
});

test('a major upgrade blocked by other packages explains why and needs review', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = phpmailerMajorUpgradeTask($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(
        auditSequence: [phpmailerAudit(true), phpmailerAudit(true)],
        showSequence: [['versions' => ['6.12.0'], 'latest' => '7.4.1']],
        majorUpdateSucceeds: false,
        composerJson: ['require' => ['phpmailer/phpmailer' => '^6.9']],
    ));

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->events()->where('status', 'needs_review')->first()?->message)
        ->toContain('only fixed in 7.x')
        ->toContain('drupal/symfony_mailer 1.6.0 requires phpmailer/phpmailer (^6.9)')
        ->and($task->validations()->where('type', 'major_upgrade')->value('status'))->toBe('failed')
        ->and($task->pull_request_number)->toBeNull();
});

test('major upgrade pull requests are flagged in the title and body', function (): void {
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    $task = phpmailerMajorUpgradeTask($site);
    $task->update(['branch' => 'pilot/security/phpmailer']);
    $task->validations()->create(['type' => 'major_upgrade', 'status' => 'needs_review', 'output' => 'phpmailer/phpmailer: 6.12.0 → 7.4.1 (composer.json constraint changed as ^7.0)']);
    Http::fake([
        'api.github.com/repos/acme/site/pulls?*' => Http::response([]),
        'api.github.com/repos/acme/site/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/acme/site/pull/7']),
    ]);

    app(App\Services\GitHubService::class)->createSecurityPullRequest($task);

    Http::assertSent(fn (Illuminate\Http\Client\Request $request): bool => $request->method() === 'POST'
        && str_starts_with((string) $request['title'], '⚠️ Major upgrade')
        && str_contains((string) $request['body'], 'Major version upgrade: review carefully')
        && str_contains((string) $request['body'], 'phpmailer/phpmailer: 6.12.0 → 7.4.1')
        && str_contains((string) $request['body'], 'will not merge this pull request automatically'));
});

test('a transitive major is reached by updating the package that pins it, without touching composer.json', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = phpmailerMajorUpgradeTask($site);
    $provisioner = fakePilotProvisioner(
        auditSequence: [phpmailerAudit(true), phpmailerAudit(true), phpmailerAudit(false)],
        showSequence: [['versions' => ['6.12.0'], 'latest' => '7.5.0'], ['versions' => ['1.4.0']], ['versions' => ['7.5.0']], ['versions' => ['1.6.0']], ['versions' => ['7.5.0']]],
        composerJson: ['name' => 'acme/site', 'require' => ['drupal/smtp' => '^1.4']],
        dependsOutput: "acme/site    dev-main  requires drupal/smtp (^1.4)\ndrupal/smtp  1.4.0     requires phpmailer/phpmailer (^6.1.7)\n",
    );
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, $provisioner);

    runPilotPreparation($task);

    expect($provisioner->constraintUpdates)->toBe([])
        ->and($provisioner->composerUpdates)->toBe([['phpmailer/phpmailer'], ['phpmailer/phpmailer', 'drupal/smtp']])
        ->and($task->majorUpgrades())->toBe(['phpmailer/phpmailer: 6.12.0 → 7.5.0 (by updating drupal/smtp 1.4.0 → 1.6.0; composer.json unchanged)'])
        ->and($task->refresh()->state)->not->toBe(PilotTaskState::NeedsReview);
});

function webformAudit(): array
{
    return ['success' => true, 'output' => json_encode(['advisories' => ['drupal/webform' => [['advisoryId' => 'SA-CONTRIB-2026-050', 'title' => 'Webform access bypass', 'affectedVersions' => '<6.3.2']]]]), 'exit_code' => 1, 'error_output' => ''];
}

test('advisories the preview audit finds for other packages are fixed in the same run', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    $provisioner = fakePilotProvisioner(auditSequence: [webformAudit()]);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, $provisioner);

    runPilotPreparation($task);

    expect($provisioner->composerUpdates)->toBe([['drupal/core', 'drupal/core-*'], ['drupal/webform']])
        ->and($task->refresh()->advisoryFindings()->pluck('package')->all())->toEqualCanonicalizing(['drupal/core', 'drupal/webform'])
        ->and($task->events()->where('type', 'advisories_included')->value('message'))->toContain('drupal/webform');
});

test('advisories another run is handling, or that a normal update cannot fix, are left out', function (bool $otherRun): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = pilotSecurityTask($site);
    if ($otherRun) {
        $other = PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_audit_id' => $task->finding->security_audit_id, 'state' => PilotTaskState::NeedsReview, 'branch' => 'pilot/security/other']);
        $webform = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $task->finding->security_audit_id, 'package' => 'drupal/webform', 'advisory_id' => 'SA-CONTRIB-2026-050', 'installed_version' => '6.3.1', 'status' => 'actionable', 'detected_at' => now()]);
        $other->findings()->sync([$webform->id]);
    }
    $provisioner = fakePilotProvisioner(auditSequence: $otherRun ? [webformAudit()] : [webformAudit(), webformAudit()]);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, $provisioner);

    runPilotPreparation($task);

    expect($task->refresh()->advisoryFindings()->pluck('package')->all())->toBe(['drupal/core'])
        ->and($provisioner->composerUpdates)->toBe($otherRun ? [['drupal/core', 'drupal/core-*']] : [['drupal/core', 'drupal/core-*'], ['drupal/webform']]);
})->with(['handled by another run' => true, 'not fixed by a normal update' => false]);

function blockedHtml5Task(Site $site): PilotTask
{
    $task = pilotSecurityTask($site);
    $email = $task->finding;
    $email->update(['package' => 'egulias/email-validator', 'advisory_id' => 'PKSA-q5t3-8g8c-p7t9', 'installed_version' => '4.0.4', 'affected_versions' => '<=4.0.5']);
    $html5 = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $email->security_audit_id, 'package' => 'masterminds/html5', 'advisory_id' => 'PKSA-c9ft-2xk7-hwc7', 'installed_version' => '2.10.1', 'affected_versions' => '<=2.12.0', 'fixed_version' => '2.12.0', 'status' => 'actionable', 'detected_at' => now()]);
    $task->update(['security_finding_id' => null, 'security_audit_id' => $email->security_audit_id]);
    $task->findings()->sync([$email->id, $html5->id]);

    return $task->refresh();
}

function html5Audit(): array
{
    return ['success' => true, 'output' => json_encode(['advisories' => ['masterminds/html5' => [['advisoryId' => 'PKSA-c9ft-2xk7-hwc7', 'affectedVersions' => '<=2.12.0']]]]), 'exit_code' => 1, 'error_output' => ''];
}

test('a package held back by another one moves to its own run so the other fixes still ship', function (): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = blockedHtml5Task($site);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(
        audit: html5Audit(),
        show: ['versions' => ['2.12.0'], 'latest' => '2.13.1'],
        composerJson: ['name' => 'acme/site', 'require' => ['drupal/core-recommended' => '^11.5']],
        whyNotOutput: "drupal/core-recommended 11.5.1 requires masterminds/html5 (~2.12.0) \n",
    ));

    runPilotPreparation($task);

    $separate = PilotTask::query()->where('site_id', $site->id)->whereKeyNot($task->id)->sole();
    $html5 = SecurityFinding::query()->where('package', 'masterminds/html5')->sole();
    expect($task->refresh()->state)->toBe(PilotTaskState::ReadyForReview)
        ->and($task->advisoryFindings()->pluck('package')->all())->toBe(['egulias/email-validator'])
        ->and($task->events()->where('type', 'advisories_separated')->value('message'))->toContain("Run #{$separate->id}")
        ->and($separate->state)->toBe(PilotTaskState::NeedsReview)
        ->and($separate->advisoryFindings()->pluck('package')->all())->toBe(['masterminds/html5'])
        ->and($separate->needsReviewReason())->toContain('drupal/core-recommended 11.5.1 only allows ~2.12.0, but the newest release is 2.13.1')
        ->and($html5->fixed_version)->toBeNull()
        ->and(app(PilotSecurityService::class)->coveringTask($site, $html5)?->id)->toBe($separate->id);
    Notification::assertSentTo($user, PilotSecurityNeedsReviewNotification::class, fn (PilotSecurityNeedsReviewNotification $notification): bool => $notification->task->is($separate));
    Notification::assertSentTo($user, PilotSecurityReadyNotification::class, fn (PilotSecurityReadyNotification $notification): bool => $notification->task->is($task));

    $this->actingAs($user)->get(route('security-updates.show', [$site->slug, $separate]))
        ->assertOk()
        ->assertSee('only allows ~2.12.0')
        ->assertSee('Update not applied yet');

    $rerun = app(PilotSecurityService::class)->rerun($separate, $user);
    expect($rerun->findings()->pluck('package')->all())->toBe(['masterminds/html5']);
});

test('a run whose only package is blocked stops with the reason and starts no other run', function (string $latest, string $whyNot, string $expected): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task = blockedHtml5Task($site);
    $task->findings()->sync(SecurityFinding::query()->where('package', 'masterminds/html5')->pluck('id')->all());
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(
        audit: html5Audit(),
        show: ['versions' => ['2.12.0'], 'latest' => $latest],
        composerJson: ['name' => 'acme/site', 'require' => []],
        whyNotOutput: $whyNot,
    ));

    runPilotPreparation($task);

    expect($task->refresh()->state)->toBe(PilotTaskState::NeedsReview)
        ->and($task->needsReviewReason())->toContain($expected)
        ->and(PilotTask::query()->where('site_id', $site->id)->count())->toBe(1)
        ->and($task->pull_request_number)->toBeNull();
})->with([
    'its own composer.json' => ['2.13.1', 'acme/site dev-main requires masterminds/html5 (~2.12.0)', 'composer.json only allows ~2.12.0'],
    'another package as well as composer.json' => ['2.13.1', "acme/site dev-main requires masterminds/html5 (~2.12.0)\nacme/theme 1.0.0 requires masterminds/html5 (^2.12.0 <2.13)", 'acme/theme 1.0.0 only allows ^2.12.0 <2.13'],
    'no fixed release' => ['2.12.0', '', 'no fixed version to update to yet'],
    'nothing Composer can name' => ['2.13.1', 'There is no installed package depending on it', 'A version constraint may be blocking'],
]);

test('pilot audit link migration rolls back and migrates again', function (): void {
    $migration = require database_path('migrations/2026_12_10_000000_allow_reruns_to_share_pilot_audit.php');

    $migration->down();
    $migration->up();

    $site = Site::factory()->create();
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_audit_id' => $audit->id, 'branch' => 'pilot/a']);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_audit_id' => $audit->id, 'branch' => 'pilot/b']);

    expect(PilotTask::where('security_audit_id', $audit->id)->count())->toBe(2);
});

test('run page leads with review actions and groups advisories by package', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->create(['user_id' => $user->id, 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $task = pilotSecurityTask($site);
    $make = fn (string $package, string $advisory, string $severity) => SecurityFinding::create([
        'site_id' => $site->id, 'security_audit_id' => $task->finding->security_audit_id, 'package' => $package, 'advisory_id' => $advisory,
        'severity' => $severity, 'installed_version' => '3.0.0', 'fixed_version' => '3.0.1', 'status' => 'actionable', 'detected_at' => now(),
    ]);
    $task->findings()->sync([$task->security_finding_id, $make('twig/twig', 'GHSA-1', 'medium')->id, $make('twig/twig', 'GHSA-2', 'critical')->id]);
    $task->forceFill(['state' => PilotTaskState::ReadyForReview])->save();
    $task->validations()->create(['type' => 'code_changes', 'status' => 'passed', 'output' => 'composer.lock | 4 ++--']);
    $task->validations()->create(['type' => 'config_changes', 'status' => 'needs_review', 'output' => 'system.site (Different)']);
    $task->validations()->create(['type' => 'drush_status', 'name' => 'Drush status', 'status' => 'passed', 'output' => 'ok']);

    $html = (string) $this->actingAs($user)->get(route('security-updates.show', [$site->slug, $task]))->assertOk()->getContent();

    expect(strpos($html, 'Compare changes'))->toBeLessThan(strpos($html, 'data-pilot-progress'))
        ->and(substr_count($html, 'data-pilot-package="twig/twig"'))->toBe(1)
        ->and(substr_count($html, 'data-pilot-package="drupal/core"'))->toBe(1)
        ->and(strpos($html, 'data-pilot-package="twig/twig"'))->toBeLessThan(strpos($html, 'data-pilot-package="drupal/core"'))
        ->and($html)->toContain('3 advisories in 2 packages')
        ->and($html)->toContain('1 of 1 passed')
        ->and($html)->toMatch('/<details(?![^>]*\sopen\b)[^>]*data-pilot-code-changes/')
        ->and($html)->toMatch('/<details[^>]*\sopen\b[^>]*data-pilot-config-changes/');
});

test('covered advisory events are reworded so a run does not point at itself', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $own = $site->pilotEvents()->create(['pilot_task_id' => $task->id, 'type' => 'advisories_already_covered', 'status' => 'covered', 'message' => "23 advisories found by this audit are already being handled by run #{$task->id}."]);
    $single = $site->pilotEvents()->create(['pilot_task_id' => $task->id, 'type' => 'advisories_already_covered', 'status' => 'covered', 'message' => "1 advisory found by this audit is already being handled by run #{$task->id}."]);

    $migration = require database_path('migrations/2026_12_10_140000_reword_self_referencing_covered_advisory_events.php');
    $migration->up();

    expect($own->refresh()->message)->toBe('A new audit found 23 advisories that this run already covers.')
        ->and($single->refresh()->message)->toBe('A new audit found 1 advisory that this run already covers.');

    $migration->down();

    expect($own->refresh()->message)->toBe("23 advisories found by this audit are already being handled by run #{$task->id}.");
});

test('the daytime retry audits again only the sites whose latest audit failed in the last day', function (): void {
    Queue::fake();
    $failed = Site::factory()->create(['slug' => 'failed-site', 'status' => 'active', 'billing_status' => 'active']);
    $failed->securityAudits()->create(['status' => 'failed', 'failure' => 'Pod offline', 'started_at' => now(), 'completed_at' => now()]);
    $recovered = Site::factory()->create(['slug' => 'recovered-site', 'status' => 'active', 'billing_status' => 'active']);
    $recovered->securityAudits()->create(['status' => 'failed', 'failure' => 'Pod offline', 'started_at' => now(), 'completed_at' => now()]);
    $recovered->securityAudits()->create(['status' => 'secure', 'started_at' => now(), 'completed_at' => now()]);
    $old = Site::factory()->create(['slug' => 'old-failure', 'status' => 'active', 'billing_status' => 'active']);
    $audit = $old->securityAudits()->create(['status' => 'failed', 'failure' => 'Pod offline', 'started_at' => now(), 'completed_at' => now()]);
    $audit->forceFill(['created_at' => now()->subDays(2)])->save();

    $this->artisan('lifna:security-updates', ['--failed-only' => true])->assertSuccessful();

    Queue::assertPushed(SecurityUpdateCheckJob::class, 1);
    Queue::assertPushed(SecurityUpdateCheckJob::class, fn (SecurityUpdateCheckJob $job): bool => $job->uniqueId() === "pilot-security-audit:{$failed->id}");
});

test('an audit job that crashes still leaves a failed audit the customer can see', function (): void {
    $site = Site::factory()->create();

    (new SecurityUpdateCheckJob($site))->failed(new RuntimeException('Pod job timed out after 300 seconds.'));

    $audit = $site->securityAudits()->latest('id')->firstOrFail();
    expect($audit->status)->toBe('failed')
        ->and($audit->failure)->toContain('Pod job timed out')
        ->and($site->pilotEvents()->where('type', 'audit_failed')->exists())->toBeTrue();
});

test('a failed attempt says why and that Lifna will try again, and nothing on the page still looks busy', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);
    $task->transitionTo(PilotTaskState::Planning, 'Planning.');
    $task->transitionTo(PilotTaskState::BranchCreated, 'Branch created.');
    $task->transitionTo(PilotTaskState::UpdateApplied, 'Update started.');
    $task->forceFill(['repair_attempts' => 1])->save();
    $task->transitionTo(PilotTaskState::Failed, 'Production data sync failed: no database yet.');

    expect(collect($task->refresh()->progress())->pluck('status', 'key')->all())
        ->toBe(['queued' => 'done', 'branch' => 'done', 'preview' => 'stopped', 'validation' => 'pending', 'ci' => 'pending', 'done' => 'pending']);

    $this->actingAs($user)->get(route('security-updates.show', [$site->slug, $task]))
        ->assertOk()
        ->assertSeeInOrder(['Failed, and will be tried again', 'Lifna will try again by itself. 1 of ' . PilotTask::MAX_REPAIR_ATTEMPTS . ' attempts used.', 'Stopped at step 3 of 6', 'Why it stopped', 'Production data sync failed: no database yet.'])
        ->assertSee('data-pilot-stage="stopped"', false)
        ->assertDontSee('data-state="current"', false);

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('Failed')->assertDontSee('Ready for review');
});

test('the security page lists each package once with its vulnerabilities folded inside', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);
    foreach (['GHSA-1' => 'medium', 'GHSA-2' => 'critical', 'GHSA-3' => 'high'] as $advisory => $severity) {
        SecurityFinding::create([
            'site_id' => $site->id, 'security_audit_id' => $task->finding->security_audit_id, 'package' => 'twig/twig', 'advisory_id' => $advisory,
            'severity' => $severity, 'installed_version' => '3.0.0', 'fixed_version' => '3.0.1', 'status' => 'actionable', 'detected_at' => now(),
        ]);
    }

    $html = (string) $this->actingAs($user)->get(route('security-updates.index', $site->slug))->assertOk()
        ->assertSee('in 2 packages')
        ->assertSee('Updates available in run #' . $task->id)
        ->assertSee('A fix starts after the next audit')
        ->getContent();

    expect(substr_count($html, 'data-pilot-package="twig/twig"'))->toBe(1)
        ->and($html)->toContain('3 vulnerabilities: 1 critical · 1 high · 1 moderate')
        ->and(strpos($html, 'data-pilot-package="twig/twig"'))->toBeLessThan(strpos($html, 'data-pilot-package="drupal/core"'));
});

test('a blocked update is never described as ready, wherever its state is shown', function (): void {
    [$user, $site] = pilotSecurityOwner();
    $task = pilotSecurityTask($site);
    $task->update(['state' => PilotTaskState::NeedsReview]);

    expect(app(App\Services\PilotSecurityStatus::class)->counts($site))->toMatchArray(['ready' => 0, 'blocked' => 1])
        ->and(PilotTaskState::NeedsReview->label())->toBe('Blocked');

    foreach ([route('sites.index'), route('sites.show', $site->slug), route('security-updates.index', $site->slug), route('security-updates.show', [$site->slug, $task])] as $page) {
        $this->actingAs($user)->get($page)->assertOk()->assertSee('locked')->assertDontSee('ready for review')->assertDontSee('Ready for review');
    }
});
