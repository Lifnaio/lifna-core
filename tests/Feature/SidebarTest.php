<?php

use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;

test('site navigation exposes the active page in the header and the site sidebar', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
    ]);

    $response = $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk();

    $html = $response->getContent();

    // Security in the site sidebar and the breadcrumb's last crumb; the header carries no section links.
    expect(preg_match_all('/\saria-current="page"/', (string) $html))->toBe(2)
        ->and($html)->toMatch('/aria-label="Breadcrumb".*aria-current="page"\s*>Security</s')
        ->and($html)->not->toContain('Lifna Pilot')
        ->and($html)->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Security</span>')
        ->and($html)->toContain('aria-label="Site"')
        ->and($html)->toContain('aria-label="Open site navigation"')
        ->and($html)->toContain('Close site navigation')
        ->and($html)->toContain('data-all-sites')
        ->and($html)->not->toContain('Primary navigation')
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
        ->toContain('data-site-switcher')
        ->toContain('Jane')
        ->toContain('jane')
        ->toContain('href="' . route('sites.show', $site->slug) . '"')
        ->toContain('href="' . route('sites.settings', $site->slug) . '"')
        ->not->toContain('href="' . route('sites.env-vars', $site->slug) . '"')
        ->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Overview</span>')
        ->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Settings</span>');
});

test('export lives under settings, so the sidebar marks Settings active on the export page', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();

    $html = (string) $this->actingAs($user)->get(route('exports.create', $site->slug))->assertOk()->getContent();

    $settings = preg_quote(route('sites.settings', $site->slug), '/');
    expect(preg_match_all('/href="' . $settings . '"\s+data-nav-item\s+aria-current="page"/', $html))->toBe(1)
        ->and($html)->not->toMatch('/href="' . preg_quote(route('exports.create', $site->slug), '/') . '"\s+data-nav-item/');
});

test('project variables page sits under settings now that variables left the sidebar', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
    ]);

    $html = $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->getContent();

    $settingsHref = preg_quote(route('sites.settings', $site->slug), '/');

    expect(preg_match_all('/href="' . $settingsHref . '"\s+data-nav-item\s+aria-current="page"/', (string) $html))->toBe(1)
        ->and($html)->toContain('Variables and secrets');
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

    expect((string) $html)
        ->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Security</span>')
        ->not->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Security updates</span>')
        ->toContain('<span class="sr-only">, 1 security update pending</span>');
});

test('site navigation names the most severe pending advisory beside the security count', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    foreach ([['SA-1', 'low'], ['SA-2', 'critical']] as [$advisory, $severity]) {
        $finding = SecurityFinding::create(['site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'drupal/core', 'advisory_id' => $advisory, 'severity' => $severity, 'status' => 'actionable', 'detected_at' => now()]);
        PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $finding->id]);
    }

    $html = (string) $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()->getContent();

    expect($html)->toContain('<span class="sr-only">, 2 security updates pending, critical severity</span>');
});

test('the account menu holds the account links and signs out with a form', function (): void {
    $user = User::factory()->create(['email' => 'a-very-long-email-address@example.com']);

    $html = (string) $this->actingAs($user)->get(route('account.show'))->assertOk()->getContent();

    expect($html)
        ->toContain('id="account-menu-button"')
        ->toContain('a-very-long-email-address@example.com')
        ->toContain('data-submit-form="sign-out"')
        ->toMatch('/<form id="sign-out" method="POST" action="' . preg_quote(route('logout'), '/') . '"/');
});

test('switching site keeps the section when its address only needs the site', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['name' => 'Jane', 'slug' => 'jane']);
    $other = Site::factory()->for($user)->create(['name' => 'Other', 'slug' => 'other']);

    $html = (string) $this->actingAs($user)->get(route('deployments.index', $site->slug))->assertOk()->getContent();

    expect($html)->toContain('href="' . route('deployments.index', $other->slug) . '"');
});

test('workspace pages show no site switcher or site sidebar', function (): void {
    $user = User::factory()->create();
    Site::factory()->for($user)->create(['name' => 'Jane', 'slug' => 'jane']);

    $html = (string) $this->actingAs($user)->get(route('sites.index'))->assertOk()->getContent();

    expect($html)->not->toContain('data-site-switcher')->not->toContain('id="site-nav"');
});
