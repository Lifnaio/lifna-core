<?php

use App\Enums\PilotTaskState;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Notifications\DeployFailedNotification;
use App\Services\DeploymentService;
use Illuminate\Support\Facades\Http;

function pendingDeploySite(User $user): array
{
    $site = Site::factory()->for($user)->create([
        'name' => 'Penrith Canoe Club',
        'slug' => 'penrith-canoe-club',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/penrith.git',
        'github_webhook_checked_at' => now(),
    ]);
    $prod = Environment::factory()->for($site)->create([
        'name' => 'main', 'slug' => 'main', 'type' => 'production', 'branch' => 'main', 'deploy_mode' => 'manual', 'drupal_installed_at' => now()->subMonth(),
    ]);

    return [$site, $prod];
}

function queueDeploy(Site $site, Environment $env, string $hash, string $message): Deployment
{
    return Deployment::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'branch' => $env->branch,
        'commit_hash' => $hash,
        'commit_message' => $message,
        'status' => 'queued',
        'trigger' => 'auto',
        'steps' => [],
    ]);
}

test('site overview shows one production deploy card with a single deploy button', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site, $prod] = pendingDeploySite($user);
    queueDeploy($site, $prod, '913bb512dd00', 'Merge pull request #106 from acme/pilot/security Security: update drupal/webform');
    Http::fake();

    $response = $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('data-site-pending-deploy', false)
        ->assertSee('1 change ready to deploy')
        ->assertDontSee('bg-amber-600', false)
        ->assertSee('913bb51')
        ->assertSee(route('deployments.release-queue', [$site->slug, 'main']), false)
        ->assertSee('data-env-deploy-ready', false)
        ->assertSee('1 deploy waiting for release');

    expect(substr_count((string) $response->getContent(), route('deployments.release-queue', [$site->slug, 'main'])))->toBe(1);
});

test('pilot update environments and branch deletion pushes never show as deploy ready', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site, $prod] = pendingDeploySite($user);
    $update = Environment::factory()->for($site)->create([
        'name' => 'security-115', 'slug' => 'security-115', 'type' => 'update', 'branch' => 'pilot/security/run-535',
        'deploy_mode' => 'manual', 'source_environment_id' => $prod->id,
    ]);
    queueDeploy($site, $update, 'd416ae3aa000', 'Pilot | Security updates for run 129');
    queueDeploy($site, $prod, str_repeat('0', 40), 'main');
    Http::fake();

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertDontSee('data-site-pending-deploy', false)
        ->assertDontSee('data-env-deploy-ready', false)
        ->assertDontSee('data-nav-deploy-ready', false)
        ->assertDontSee(route('deployments.release-queue', [$site->slug, 'security-115']), false);

    expect($site->queuedDeployments()->count())->toBe(0)
        ->and($prod->pendingDeployments()->count())->toBe(0);
});

test('non-production environments with a deploy waiting only get a badge', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site, $prod] = pendingDeploySite($user);
    $staging = Environment::factory()->for($site)->create([
        'name' => 'staging', 'slug' => 'staging', 'type' => 'development', 'branch' => 'develop',
        'deploy_mode' => 'manual', 'source_environment_id' => $prod->id,
    ]);
    queueDeploy($site, $staging, '9d0e11f2ab00', 'Add cancelled membership state');
    Http::fake();

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertDontSee('data-site-pending-deploy', false)
        ->assertSee('data-env-deploy-ready', false)
        ->assertDontSee(route('deployments.release-queue', [$site->slug, 'staging']), false);
});

test('site overview hides the deploy banner when nothing is queued', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site] = pendingDeploySite($user);
    Http::fake();

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertDontSee('data-site-pending-deploy', false)
        ->assertDontSee('data-env-deploy-ready', false)
        ->assertDontSee('data-nav-deploy-ready', false);
});

test('sites list flags sites with a deploy waiting', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site, $prod] = pendingDeploySite($user);
    queueDeploy($site, $prod, 'a41c9e2f0b11', 'Fix membership expiry');
    Site::factory()->for($user)->create(['name' => 'Settle Railway', 'slug' => 'settle-railway']);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('1 change to release')
        ->assertSee('data-site-deploy-ready', false);
});

test('site overview collapses unprovisioned github branches into a disclosure', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site] = pendingDeploySite($user);
    $site->git_token = 'gho_site_token';
    $site->save();

    Http::fake([
        'https://api.github.com/repos/acme/penrith/branches*' => Http::response([
            ['name' => 'main'],
            ['name' => 'codex/one'],
            ['name' => 'codex/two'],
        ]),
    ]);

    $this->actingAs($user)
        ->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('data-branch-row="codex/one"', false)
        ->assertSee('data-branch-row="codex/two"', false);
});

test('a successful deploy clears queued pushes it already includes', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id, 'branch' => 'main', 'deploy_mode' => 'manual']);
    $covered = queueDeploy($site, $env, 'abc1234', 'Earlier push');
    $covered->forceFill(['created_at' => now()->subMinute()])->save();

    app(DeploymentService::class)->deploy($site, $env, 'main', null, 'manual');

    expect($covered->fresh()->status)->toBe('cancelled')
        ->and($covered->fresh()->log)->toContain('Included in deployment #')
        ->and($env->queuedDeployments()->count())->toBe(0);
});

test('deploy failed email falls back to the branch when the environment is gone', function (): void {
    $user = User::factory()->create(['name' => 'Chris']);
    $site = Site::factory()->for($user)->create(['name' => 'Penrith']);
    $env = Environment::factory()->for($site)->create(['name' => 'staging', 'branch' => 'develop']);
    $deployment = queueDeploy($site, $env, 'abc1234', 'Push');
    $env->delete();

    $mail = (new DeployFailedNotification($deployment->fresh()))->toMail($user);

    expect($mail->subject)->toBe('[Lifna] Deploy failed — Penrith / develop');
});

function openSecurityTask(Site $site, PilotTaskState $state = PilotTaskState::ReadyForReview): PilotTask
{
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    $finding = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'drupal/webform', 'advisory_id' => 'SA-' . $site->id . '-' . $state->value, 'status' => 'actionable', 'detected_at' => now()]);

    return PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id, 'state' => $state]);
}

test('site switcher marks sites with a deploy waiting or open security updates', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site, $prod] = pendingDeploySite($user);
    queueDeploy($site, $prod, '913bb512dd00', 'Security: update drupal/webform');
    $pottery = Site::factory()->for($user)->create(['name' => 'Kestrel Ceramics', 'slug' => 'kestrel-ceramics']);
    openSecurityTask($pottery);
    $quiet = Site::factory()->for($user)->create(['name' => 'Settle Railway', 'slug' => 'settle-railway']);
    openSecurityTask($quiet, PilotTaskState::Resolved);
    Http::fake();

    $content = (string) $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('1 security update open')
        ->getContent();

    // One switcher, at the top of the site sidebar (which becomes the drawer on phones).
    expect(substr_count($content, ' · deploy waiting'))->toBe(1)
        ->and(substr_count($content, ' · 1 security update open'))->toBe(1);
});

test('sites list says how many security updates wait for a person', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['name' => 'Kestrel Ceramics', 'slug' => 'kestrel-ceramics']);
    openSecurityTask($site);
    openSecurityTask($site, PilotTaskState::Testing);
    openSecurityTask($site, PilotTaskState::Failed);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-site-security-updates', false)
        ->assertSee('1 security update to review')
        ->assertDontSee('3 security updates');
});
