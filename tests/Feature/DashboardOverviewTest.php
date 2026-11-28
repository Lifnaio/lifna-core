<?php

use App\Enums\PilotTaskState;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('dashboard failed deploy and security update cards link to overview pages', function (): void {
    $user = User::factory()->create();
    Site::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('href="' . route('dashboard.failed-deploys') . '"', false)
        ->assertSee('href="' . route('dashboard.security-updates') . '"', false);
});

test('dashboard activity is scoped to the current user sites', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $site = Site::factory()->for($user)->create(['name' => 'Visible Site']);
    $otherSite = Site::factory()->for($other)->create(['name' => 'Private Site']);
    Action::create(['site_id' => $site->id, 'type' => 'deploy', 'status' => 'success', 'message' => 'Visible activity']);
    Action::create(['site_id' => $otherSite->id, 'type' => 'deploy', 'status' => 'failed', 'message' => 'Private activity']);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSee('Visible Site')->assertDontSee('Private Site')->assertDontSee('Private activity');
});

test('dashboard security alert uses the update count and links to reviews', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);

    foreach (range(1, 2) as $number) {
        $finding = SecurityFinding::create([
            'site_id' => $site->id,
            'security_audit_id' => $audit->id,
            'package' => 'drupal/module-' . $number,
            'advisory_id' => 'SA-' . $number,
            'status' => 'actionable',
            'detected_at' => now(),
        ]);

        PilotTask::create([
            'site_id' => $site->id,
            'type' => 'security_update',
            'security_finding_id' => $finding->id,
            'state' => PilotTaskState::ReadyForReview,
        ]);
    }

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSeeText('2 security updates are')
        ->assertSeeText('awaiting your approval.')
        ->assertSee('Review updates')
        ->assertSee('href="' . route('dashboard.security-updates') . '"', false);
});

test('failed deploy overview lists only current user failed deploys from the last day', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Client Portal']);
    $otherSite = Site::factory()->create(['user_id' => $otherUser->id, 'name' => 'Other Portal']);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'name' => 'Production']);

    $visibleAction = Action::create([
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Composer install failed',
        'created_at' => now()->subHour(),
        'updated_at' => now()->subHour(),
    ]);
    $oldAction = Action::create([
        'site_id' => $site->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Old failure',
    ]);
    DB::table('actions')
        ->where('id', $oldAction->id)
        ->update(['created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    Action::create([
        'site_id' => $otherSite->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Someone else failure',
    ]);

    $this->actingAs($user)
        ->get(route('dashboard.failed-deploys'))
        ->assertOk()
        ->assertSee('Client Portal')
        ->assertSee('Production')
        ->assertSee('Composer install failed')
        ->assertSee(route('actions.show', [$site->slug, $visibleAction->id]), false)
        ->assertDontSee('Old failure')
        ->assertDontSee('Someone else failure')
        ->assertDontSee('Other Portal');
});

test('security updates overview lists only current user Pilot reviews', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Main Site']);
    $otherSite = Site::factory()->create(['user_id' => $otherUser->id, 'name' => 'Other Site']);
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    $finding = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'drupal/core', 'advisory_id' => 'SA-1', 'status' => 'actionable', 'detected_at' => now()]);
    $visibleTask = PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id, 'state' => PilotTaskState::ReadyForReview]);
    $otherAudit = $otherSite->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    $otherFinding = SecurityFinding::create(['site_id' => $otherSite->id, 'security_audit_id' => $otherAudit->id, 'package' => 'drupal/other', 'advisory_id' => 'SA-2', 'status' => 'actionable', 'detected_at' => now()]);
    PilotTask::create(['site_id' => $otherSite->id, 'type' => 'security_update', 'security_finding_id' => $otherFinding->id, 'state' => PilotTaskState::ReadyForReview]);

    $this->actingAs($user)
        ->get(route('dashboard.security-updates'))
        ->assertOk()
        ->assertSee('Main Site')
        ->assertSee('drupal/core')
        ->assertSee('Ready For Review')
        ->assertSee(route('security-updates.show', [$site->slug, $visibleTask->id]), false)
        ->assertDontSee('Other Site');
});
