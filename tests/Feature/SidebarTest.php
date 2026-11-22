<?php

use App\Models\SecurityUpdateRun;
use App\Models\Site;
use App\Models\User;

test('site sidebar exposes the active page and switcher controls', function (): void {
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
        ->and(substr_count((string) $html, '<div class="relative px-1" data-project-switcher>'))->toBe(2)
        ->and($html)->toContain('Security updates')
        ->and($html)->toContain('aria-haspopup="menu"')
        ->and($html)->toContain('aria-expanded="false"')
        ->and($html)->toContain('data-sidebar-collapse')
        ->and($html)->toContain('data-sidebar-expand-brand')
        ->and($html)->toContain('aria-label="Expand sidebar"')
        ->and($html)->toContain('localStorage.setItem(sidebarPreferenceKey, String(collapsed))')
        ->and($html)->toContain('Hosting')
        ->and($html)->toContain('Workspace settings')
        ->and($html)->toContain('Account settings')
        ->and($html)->toContain('lifnaProjectSwitcherDocumentReady')
        ->and($html)->toContain('Close navigation');
});

test('project variables page is active under env variables, not settings', function (): void {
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

    expect(substr_count((string) $html, 'aria-current="page"'))->toBe(2)
        ->and(preg_match_all('/href="' . $envVarsHref . '"\s+aria-current="page"/', (string) $html))->toBe(2)
        ->and(preg_match_all('/href="' . $settingsHref . '"\s+aria-current="page"/', (string) $html))->toBe(0)
        ->and($html)->toContain('Env variables')
        ->and($html)->toContain('Project variables');
});

test('site sidebar shows update package count when updates are found', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
    ]);

    $run = SecurityUpdateRun::create([
        'site_id' => $site->id,
        'status' => 'packages_found',
        'started_at' => now(),
    ]);

    foreach (['drupal/core', 'drupal/core-recommended'] as $package) {
        $run->packages()->create([
            'package_name' => $package,
            'current_version' => '11.4.3',
            'new_version' => '11.4.4',
            'package_type' => 'core',
            'is_security_update' => true,
            'selected' => true,
        ]);
    }

    $html = $this->actingAs($user)
        ->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->getContent();

    expect(substr_count((string) $html, 'aria-label="2 updates found"'))->toBe(2);
});
