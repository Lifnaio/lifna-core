<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;

test('main url resolves the verified live domain without eager loaded relations', function (): void {
    $site = Site::factory()->create(['slug' => 'live-site']);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $freshSite = Site::query()->whereKey($site->id)->firstOrFail();

    expect($freshSite->relationLoaded('primaryDomain'))->toBeFalse()
        ->and($freshSite->relationLoaded('domains'))->toBeFalse()
        ->and($freshSite->main_url)->toBe('https://www.example.com');
});

test('opening production environment uses the verified live domain', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'open-live']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://open-live.lifna.site',
        'server_path' => 'open-live-main-data',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $this->actingAs($user)
        ->get(route('environments.open', [$site->slug, $env->slug]))
        ->assertRedirect('https://www.example.com');
});

test('production environment row shows the verified live domain by default', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'slug' => 'display-live',
        'status' => 'active',
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://display-live.lifna.site',
        'server_path' => 'display-live-main-data',
        'status' => 'active',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('https://www.example.com')
        ->assertDontSee('https://display-live.lifna.site');
});
