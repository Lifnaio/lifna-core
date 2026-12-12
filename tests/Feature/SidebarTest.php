<?php

use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;

test('site navigation exposes the active page in the customer sidebar', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
    ]);

    $response = $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk();

    $html = $response->getContent();

    expect(substr_count((string) $html, 'aria-current="page"'))->toBe(2)
        ->and($html)->not->toContain('Lifna Pilot')
        ->and($html)->toContain('<span class="truncate">Security</span>')
        ->and($html)->toContain('Primary navigation')
        ->and($html)->toContain('Close navigation')
        ->and($html)->not->toContain('Project navigation');
});

test('site sidebar stays scoped to the current site on site pages', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
    ]);

    $html = $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->getContent();

    expect((string) $html)
        ->not->toContain('aria-label="Site view"')
        ->toContain('data-project-switcher')
        ->toContain('Jane')
        ->toContain('jane')
        ->toContain('href="' . route('sites.show', $site->slug) . '"')
        ->toContain('href="' . route('sites.settings', $site->slug) . '"')
        ->toContain('href="' . route('sites.env-vars', $site->slug) . '"')
        ->toContain('Environments')
        ->toContain('Settings');
});

test('site export navigation links to the current site and marks the export page active', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();

    $html = $this->actingAs($user)->get(route('exports.create', $site->slug))->assertOk()->getContent();

    $href = preg_quote(route('exports.create', $site->slug), '/');
    expect(preg_match_all('/href="' . $href . '"\s+aria-current="page"/', (string) $html))->toBe(2);
});

test('project variables page is active under variables, not settings', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
    ]);

    $response = $this->actingAs($user)
        ->get(route('sites.env-vars', $site->slug))
        ->assertOk();

    $html = $response->getContent();
    $envVarsHref = preg_quote(route('sites.env-vars', $site->slug), '/');
    $settingsHref = preg_quote(route('sites.settings', $site->slug), '/');

    expect(substr_count((string) $html, 'aria-current="page"'))->toBe(3)
        ->and(preg_match_all('/href="' . $envVarsHref . '"\s+aria-current="page"/', (string) $html))->toBe(3)
        ->and(preg_match_all('/href="' . $settingsHref . '"\s+aria-current="page"/', (string) $html))->toBe(0)
        ->and($html)->toContain('>Variables<')
        ->and($html)->toContain('Project variables');
});

test('site navigation shows the security update count when updates are found', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
    ]);

    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    $finding = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'drupal/core', 'advisory_id' => 'SA-1', 'status' => 'actionable', 'detected_at' => now()]);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id]);

    $html = $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->getContent();

    expect(substr_count((string) $html, 'aria-label="1 security update pending"'))->toBe(2)
        ->and($html)->toContain('<span class="truncate">Security</span>')
        ->and($html)->not->toContain('<span class="truncate">Security updates</span>')
        ->and($html)->toContain('data-severity="unrated"')
        ->and($html)->toContain('bg-purple-600 text-white');
});

test('site navigation colours the security badge by the most severe pending advisory', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    foreach ([['SA-1', 'low'], ['SA-2', 'critical']] as [$advisory, $severity]) {
        $finding = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'drupal/core', 'advisory_id' => $advisory, 'severity' => $severity, 'status' => 'actionable', 'detected_at' => now()]);
        PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id]);
    }

    $html = (string) $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()->getContent();

    expect(substr_count($html, 'aria-label="2 security updates pending, critical severity"'))->toBe(2)
        ->and($html)->toContain('data-severity="critical"')
        ->and($html)->toContain('bg-red-600 text-white')
        ->and($html)->toContain('title="Security: 2 security updates pending, critical severity"');
});

test('site navigation shows medium severity security updates in amber', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    $finding = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'drupal/webform', 'advisory_id' => 'SA-3', 'title' => 'Webform - Moderately critical - Access bypass', 'status' => 'actionable', 'detected_at' => now()]);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id]);

    $html = (string) $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()->getContent();

    expect($html)->toContain('data-severity="medium"')
        ->and($html)->toContain('bg-amber-500 text-white')
        ->and($html)->toContain('aria-label="1 security update pending"');
});

test('account options button sits beside the account details instead of overlapping the email', function (): void {
    $user = User::factory()->create(['email' => 'a-very-long-email-address@example.com']);

    $html = (string) $this->actingAs($user)
        ->get(route('account.show'))
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/data-account-row class="flex items-center[^"]*">\s*<a href="[^"]*" data-account-toggle\s+class="[^"]*min-w-0 flex-1/')
        ->and($html)->toMatch('/<button type="button" data-account-options[^>]*class="flex h-8 w-8 flex-shrink-0/')
        ->and($html)->not->toMatch('/data-account-options[^>]*class="absolute/');
});
