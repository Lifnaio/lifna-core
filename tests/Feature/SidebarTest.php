<?php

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
        ->and(substr_count((string) $html, '<div class="relative mt-5" data-project-switcher>'))->toBe(2)
        ->and($html)->toContain('Security updates')
        ->and($html)->toContain('aria-haspopup="menu"')
        ->and($html)->toContain('aria-expanded="false"')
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
