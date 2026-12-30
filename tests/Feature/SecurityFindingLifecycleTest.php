<?php

use App\Enums\PilotTaskState;
use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentService;
use App\Services\PilotReconciliationService;
use App\Services\PilotSecurityService;
use App\Services\SiteStatusSummary;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

function twoPackageReport(): array
{
    return ['advisories' => [
        'drupal/core' => [['advisoryId' => 'SA-1', 'title' => 'Core issue']],
        'twig/twig' => [['advisoryId' => 'SA-2', 'title' => 'Twig issue']],
    ]];
}

function findingStatuses(Site $site): array
{
    return $site->securityFindings()->pluck('status', 'package')->sortKeys()->all();
}

test('a finding is resolved once production no longer reports it, and opens again if it returns', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $other = Site::factory()->create();
    $pilot = app(PilotSecurityService::class);
    $pilot->recordAudit($other, 'abc', twoPackageReport());

    $pilot->recordAudit($site, 'abc', twoPackageReport());
    $pilot->recordAudit($site, 'def', ['advisories' => ['twig/twig' => twoPackageReport()['advisories']['twig/twig']]]);
    expect(findingStatuses($site))->toBe(['drupal/core' => 'resolved', 'twig/twig' => 'actionable']);

    $pilot->recordAudit($site, 'ghi', ['advisories' => []]);
    expect(findingStatuses($site))->toBe(['drupal/core' => 'resolved', 'twig/twig' => 'resolved']);

    $pilot->recordAudit($site, 'abc', twoPackageReport());
    expect(findingStatuses($site))->toBe(['drupal/core' => 'actionable', 'twig/twig' => 'actionable'])
        ->and(findingStatuses($other))->toBe(['drupal/core' => 'actionable', 'twig/twig' => 'actionable']);
});

test('a failed audit leaves the findings open', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    app(PilotSecurityService::class)->recordAudit($site, 'abc', twoPackageReport());

    app(PilotSecurityService::class)->recordAudit($site, 'abc', 'not-json');
    app(PilotSecurityService::class)->recordFailure($site, null, 'Pod offline');

    expect($site->securityFindings()->open()->count())->toBe(2);
});

test('Composer and JavaScript audits only resolve their own findings', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $pilot = app(PilotSecurityService::class);
    $audit = $pilot->recordAudit($site, 'abc', twoPackageReport());
    $pilot->recordJavaScriptFindings($site, $audit, [[
        'package' => 'lodash', 'version' => '4.17.20', 'advisory_id' => '1', 'title' => 'Command injection', 'severity' => 'high',
        'vulnerable_versions' => '<4.17.21', 'url' => null, 'lockfiles' => ['package-lock.json'],
    ]]);

    $pilot->recordAudit($site, 'abc', ['advisories' => []]);
    expect(findingStatuses($site))->toBe(['drupal/core' => 'resolved', 'lodash' => 'actionable', 'twig/twig' => 'resolved']);

    $pilot->recordJavaScriptFindings($site, $audit, []);
    expect($site->securityFindings()->open()->exists())->toBeFalse();
});

test('the security page says when a fix is on the default branch but not deployed', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['git_default_branch' => 'trunk']);
    app(PilotSecurityService::class)->recordAudit($site, 'abc', twoPackageReport(), []);

    expect(findingStatuses($site))->toBe(['drupal/core' => 'awaiting_deploy', 'twig/twig' => 'awaiting_deploy'])
        ->and($site->pilotTasks()->count())->toBe(0);
    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('data-pilot-status="awaiting_deploy"', false)
        ->assertSee('Approved, waiting for deployment')
        ->assertSee('Go to deployments')
        ->assertSee('Approved, fixed on trunk, not deployed yet')
        ->assertSee('in 2 packages')
        ->assertDontSee('A fix starts after the next audit');

    $security = collect(app(SiteStatusSummary::class)->for($site->refresh()))->firstWhere('name', 'Security');
    expect($security['state'])->toBe('Fixes waiting for a deploy');

    $this->travel(1)->minutes();
    app(PilotSecurityService::class)->recordAudit($site, 'def', ['advisories' => []]);
    $this->get(route('security-updates.index', $site->slug))
        ->assertSee('data-pilot-status="secure"', false)
        ->assertSee('data-no-findings', false)
        ->assertDontSee('not deployed yet');
});

test('merging a run marks its findings as waiting for a deploy straight away', function (): void {
    $site = Site::factory()->create(['git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git', 'git_default_branch' => 'main', 'git_token' => 'test-token']);
    Queue::fake();
    app(PilotSecurityService::class)->recordAudit($site, 'abc', twoPackageReport());
    $task = $site->pilotTasks()->firstOrFail();
    $task->update(['state' => PilotTaskState::ReadyForReview]);
    Http::fake([
        'api.github.com/repos/acme/site/commits/main' => Http::response(['sha' => str_repeat('a', 40)]),
        'api.github.com/repos/acme/site/contents/composer.lock*' => Http::response(['encoding' => 'base64', 'content' => base64_encode('{"packages":[],"packages-dev":[]}')]),
    ]);
    Process::fake(['*' => Process::result(output: '{"advisories":[]}')]);

    app(PilotReconciliationService::class)->reconcile($site);

    expect($task->refresh()->state)->toBe(PilotTaskState::Resolved)
        ->and(findingStatuses($site))->toBe(['drupal/core' => 'awaiting_deploy', 'twig/twig' => 'awaiting_deploy']);
});

test('a production deploy audits again only while findings are open', function (string $type, bool $open, bool $audits): void {
    Queue::fake();
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => $type, 'branch' => 'main']);
    app(PilotSecurityService::class)->recordAudit($site, 'abc', $open ? twoPackageReport() : ['advisories' => []]);

    app(DeploymentService::class)->deploy($site, $environment, 'main');

    Queue::assertPushed(SecurityUpdateCheckJob::class, $audits ? 1 : 0);
})->with([
    'production with findings' => ['production', true, true],
    'production without findings' => ['production', false, false],
    'staging with findings' => ['staging', true, false],
]);

test('merged fixes show as being deployed while Production is deploying', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'atlas', 'pilot_security_updates_enabled' => true]);
    $environment = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'branch' => 'main']);
    $status = fn (): bool => app(App\Services\PilotSecurityStatus::class)->deploying($site);

    expect($status())->toBeFalse();
    $deployment = App\Models\Deployment::create(['site_id' => $site->id, 'environment_id' => $environment->id, 'branch' => 'main', 'status' => 'queued', 'steps' => []]);
    expect($status())->toBeFalse();
    $deployment->update(['status' => 'running']);
    expect($status())->toBeTrue();
});
