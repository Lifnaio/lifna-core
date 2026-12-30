<?php

use App\Enums\PilotTaskState;
use App\Jobs\EnsureTenantCertificatesJob;
use App\Jobs\ReconcilePilotUpdatesJob;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\AdvisoryExceptions;
use App\Services\DeploymentService;
use App\Services\EndOfLifeService;
use App\Services\MockSiteProvisioningService;
use App\Services\PilotLockAuditor;
use App\Services\PilotSecurityService;
use App\Services\Repositories\RepositoryProviderFactory;
use App\Services\SiteCardSummary;
use App\Services\SiteProvisioningService;
use App\Services\SiteStatusSummary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    Cache::forget(EndOfLifeService::CACHE_KEY);
    $this->travelTo('2026-12-27 12:00:00');
});

function htmxAdvisory(): array
{
    return ['advisoryId' => 'PKSA-jny8-frgs-hf8q', 'cve' => 'CVE-2026-15917', 'title' => 'Drupal: XSS filter permits dangerous HTMX attributes', 'affectedVersions' => '>=11.4.0,<11.4.4|<11.3.14', 'severity' => 'medium'];
}

function drupalSite(?string $version, array $site = []): Site
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->create(['user_id' => $user->id, 'status' => 'active', ...$site]);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main', 'runtime_versions' => $version === null ? null : ['drupal' => $version]]);

    return $site;
}

function auditedDrupal(array $advisories, ?string $coreVersion): SiteProvisioningService
{
    return new class($advisories, $coreVersion) extends MockSiteProvisioningService
    {
        public function __construct(private readonly array $advisories, private readonly ?string $coreVersion) {}

        public function runComposerAudit(Environment $env): array
        {
            return ['success' => true, 'output' => json_encode(['advisories' => ['drupal/core' => $this->advisories]]), 'exit_code' => 1, 'error_output' => ''];
        }

        public function runBuildCommand(Environment $env, string $command): array
        {
            return $this->coreVersion === null
                ? ['success' => false, 'output' => 'Package not found', 'exit_code' => 1]
                : ['success' => true, 'output' => json_encode(['versions' => [$this->coreVersion]]), 'exit_code' => 0];
        }
    };
}

test('the cleared advisory is dropped only for Drupal 10 core', function (?string $version, int $left): void {
    $report = ['advisories' => ['drupal/core' => [htmxAdvisory()]]];

    $result = app(AdvisoryExceptions::class)->withoutFalsePositives($report, fn (): ?string => $version);

    expect($result['advisories']['drupal/core'] ?? [])->toHaveCount($left);
})->with([
    'Drupal 10.6' => ['10.6.24', 0],
    'Drupal 11.3' => ['11.3.2', 1],
    'Drupal 9' => ['9.5.11', 1],
    'Drupal 100' => ['100.0.0', 1],
    'version not known' => [null, 1],
]);

test('real Drupal 10 advisories and other packages stay', function (): void {
    $real = ['advisoryId' => 'PKSA-cqzq-298w-4nb1', 'cve' => 'CVE-2026-132165', 'affectedVersions' => '<10.6.22'];
    $report = ['advisories' => ['drupal/core' => [htmxAdvisory(), $real], 'drupal/webform' => [htmxAdvisory()]]];

    $result = app(AdvisoryExceptions::class)->withoutFalsePositives($report, fn (): string => '10.6.1');

    expect($result['advisories']['drupal/core'])->toBe([$real])
        ->and($result['advisories']['drupal/webform'])->toHaveCount(1);
});

test('the lock file audit reads the core version from the lock', function (string $version, int $found): void {
    Process::fake(['*' => Process::result(output: json_encode(['advisories' => ['drupal/core' => [htmxAdvisory()]]]), exitCode: 1)]);

    $lock = json_encode(['packages' => [['name' => 'drupal/core', 'version' => $version]], 'packages-dev' => []]);

    expect(app(PilotLockAuditor::class)->audit($lock))->toHaveCount($found);
})->with([['10.6.24', 0], ['11.3.2', 1]]);

test('an audit of a Drupal 10 site starts no run for the cleared advisory and closes what it left behind', function (): void {
    Queue::fake();
    $site = drupalSite('10.6.24', ['git_provider' => 'github']);
    app(PilotSecurityService::class)->recordAudit($site, 'abc', ['advisories' => ['drupal/core' => [htmxAdvisory()]]]);
    expect($site->securityFindings()->value('status'))->toBe('actionable');

    foreach ([1, 2] as $night) {
        (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), auditedDrupal([htmxAdvisory()], '10.6.24'));
    }

    expect($site->securityAudits()->reorder('id', 'desc')->first()->status)->toBe('secure')
        ->and($site->securityFindings()->value('status'))->toBe('resolved')
        ->and($site->pilotTasks()->count())->toBe(1)
        ->and($site->pilotEvents()->where('type', 'advisory_not_affected')->count())->toBe(1);
    Queue::assertPushed(ReconcilePilotUpdatesJob::class, 1);
});

test('an audit keeps the advisory when the core version cannot be read', function (): void {
    Queue::fake();
    $site = drupalSite('10.6.24', ['git_provider' => null]);

    (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), auditedDrupal([htmxAdvisory()], null));

    expect($site->securityAudits()->first()->status)->toBe('findings_detected');
});

test('a run on Drupal 10 no longer stops on the cleared advisory', function (string $version, PilotTaskState $state): void {
    Notification::fake();
    Queue::fake([EnsureTenantCertificatesJob::class]);
    $site = drupalSite($version);
    $task = pilotSecurityTask($site);
    $task->finding->update(['advisory_id' => 'PKSA-jny8-frgs-hf8q', 'cve' => 'CVE-2026-15917']);
    app()->instance(RepositoryProviderFactory::class, fakeProviderFactory(fakeRepositoryProvider()));
    app()->instance(SiteProvisioningService::class, fakePilotProvisioner(
        audit: ['success' => true, 'output' => json_encode(['advisories' => ['drupal/core' => [htmxAdvisory()]]]), 'exit_code' => 1, 'error_output' => ''],
        show: ['versions' => [$version], 'latest' => '11.5.1'],
    ));

    runPilotPreparation($task);

    $message = (string) $task->events()->where('status', 'needs_review')->first()?->message;
    expect(str_contains($message, 'Composer audit still reports'))->toBe($state === PilotTaskState::NeedsReview);
})->with([
    'Drupal 10' => ['10.6.24', PilotTaskState::CiPending],
    'Drupal 11' => ['11.3.2', PilotTaskState::NeedsReview],
]);

test('only a major with no supported release left counts as ended', function (?string $detected, ?string $configured, ?int $major): void {
    $ended = app(EndOfLifeService::class)->endedDrupalMajor(drupalSite($detected, ['drupal_version' => $configured]));

    expect($ended['major'] ?? null)->toBe($major);
    if ($major !== null) {
        expect($ended['target'])->toBe(11);
    }
})->with([
    'latest Drupal 10' => ['10.6.24', null, 10],
    'Drupal 9' => ['9.5.11', null, 9],
    'an old Drupal 11 minor only needs a minor update' => ['11.2.4', null, null],
    'current Drupal 11' => ['11.5.1', null, null],
    'what is installed wins over what was configured' => ['11.5.1', '10', null],
    'configured only' => [null, '10', 10],
    'unknown' => [null, null, null],
]);

test('Drupal 10 is not reported before its end date', function (): void {
    $this->travelTo('2026-12-10 12:00:00');

    expect(app(EndOfLifeService::class)->endedDrupalMajor(drupalSite('10.6.24')))->toBeNull();
});

test('every site page carries the warning until production is upgraded', function (): void {
    $site = drupalSite('10.6.24');
    $pages = [route('sites.show', $site->slug), route('security-updates.index', $site->slug), route('sites.environments', $site->slug), route('sites.settings', $site->slug)];

    foreach ($pages as $page) {
        $this->actingAs($site->user)->get($page)->assertOk()
            ->assertSee('data-drupal-end-of-life="10"', false)
            ->assertSee('Upgrade this site to Drupal 11')
            ->assertSee('11 December 2026')
            ->assertSee(route('docs.guides.show', 'upgrade-drupal'), false);
    }

    $site->productionEnvironment->update(['runtime_versions' => ['drupal' => '11.5.1']]);
    foreach ($pages as $page) {
        $this->actingAs($site->user)->get($page)->assertOk()->assertDontSee('data-drupal-end-of-life', false);
    }
});

test('the sites list and dashboard ask for the upgrade', function (): void {
    $site = drupalSite('10.6.24');

    foreach (['sites.index', 'dashboard'] as $route) {
        $this->actingAs($site->user)->get(route($route))->assertOk()
            ->assertSee('data-site-drupal-end-of-life', false)
            ->assertSee('Drupal 10 is out of support');
    }

    expect(collect(app(SiteCardSummary::class)->for(drupalSite('11.5.1'))['needs'])->pluck('key'))->not->toContain('drupal-end-of-life');
});

test('the site overview does not call an end-of-life site up to date', function (): void {
    $site = drupalSite('10.6.24');
    app(PilotSecurityService::class)->recordAudit($site, 'abc', ['advisories' => []]);

    $security = collect(app(SiteStatusSummary::class)->for($site))->firstWhere('name', 'Security');

    expect($security['status'])->toBe('danger')->and($security['state'])->toBe('Drupal 10 is end of life');
});

test('deploying an end-of-life production reads its version again', function (string $version, int $audits): void {
    Queue::fake();
    $site = drupalSite($version);

    app(DeploymentService::class)->deploy($site, $site->productionEnvironment, 'main');

    Queue::assertPushed(SecurityUpdateCheckJob::class, $audits);
})->with([['10.6.24', 1], ['11.5.1', 0]]);
