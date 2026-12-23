<?php

use App\Models\Agency;
use App\Models\AgencyMembership;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

function agencyMemberWithSite(): array
{
    $owner = User::factory()->create();
    $member = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    AgencyMembership::create([
        'agency_id' => $agency->id,
        'user_id' => $member->id,
        'role' => 'member',
        'joined_at' => now(),
    ]);

    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'agency_id' => $agency->id,
        'env_vars' => ['STRIPE_SECRET_KEY' => 'sk_test_sensitive'],
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'type' => 'production',
        'env_vars' => ['DB_PASSWORD' => 'tenant-db-secret'],
    ]);

    return [$member, $site, $env];
}

test('agency viewer can view a site but cannot open project secrets', function (): void {
    [$member, $site] = agencyMemberWithSite();

    $this->actingAs($member)
        ->get(route('sites.show', $site->slug))
        ->assertOk();

    $this->actingAs($member)
        ->get(route('sites.env-vars', $site->slug))
        ->assertForbidden();

    $this->actingAs($member)
        ->get(route('sites.reveal-env-var', [$site->slug, 'STRIPE_SECRET_KEY']))
        ->assertForbidden();
});

test('agency viewer cannot open environment secrets or data exports', function (): void {
    [$member, $site, $env] = agencyMemberWithSite();

    $this->actingAs($member)
        ->get(route('environments.env-vars', [$site->slug, $env->slug]))
        ->assertForbidden();

    $this->actingAs($member)
        ->get(route('environments.reveal-env-var', [$site->slug, $env->slug, 'DB_PASSWORD']))
        ->assertForbidden();

    $this->actingAs($member)
        ->get(route('exports.create', $site->slug))
        ->assertForbidden();
});

test('site owner can still manage secrets and exports', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'env_vars' => ['STRIPE_SECRET_KEY' => 'sk_test_sensitive'],
    ]);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'type' => 'production',
        'env_vars' => ['DB_PASSWORD' => 'tenant-db-secret'],
    ]);

    $this->actingAs($owner)
        ->get(route('sites.env-vars', $site->slug))
        ->assertRedirect();

    $this->actingAs($owner)
        ->get(route('environments.env-vars', [$site->slug, $env->slug]))
        ->assertRedirect();

    $this->actingAs($owner)
        ->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => $env->slug]))
        ->assertOk()
        ->assertDontSee('tenant-db-secret');

    $this->actingAs($owner)
        ->get(route('exports.create', $site->slug))
        ->assertOk();
});
