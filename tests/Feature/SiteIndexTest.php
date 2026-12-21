<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

test('admin sites index shows every site with owner details in a table', function (): void {
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    $firstOwner = User::factory()->create(['name' => 'First Owner', 'email' => 'first-owner@example.com']);
    $secondOwner = User::factory()->create(['name' => 'Second Owner', 'email' => 'second-owner@example.com']);

    Site::factory()->create([
        'user_id' => $firstOwner->id,
        'name' => 'First Customer Site',
        'slug' => 'first-customer-site',
    ]);
    Site::factory()->create([
        'user_id' => $secondOwner->id,
        'name' => 'Second Customer Site',
        'slug' => 'second-customer-site',
    ]);

    $this->actingAs($admin)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('System-wide Drupal sites and account ownership.')
        ->assertSee('<th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">User</th>', false)
        ->assertSee('First Customer Site')
        ->assertSee('first-owner@example.com')
        ->assertSee('Second Customer Site')
        ->assertSee('second-owner@example.com');
});

test('customer sites index only shows their own sites', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create(['email' => 'other-owner@example.com']);

    Site::factory()->create([
        'user_id' => $user->id,
        'name' => 'Owned Site',
        'slug' => 'owned-site',
    ]);
    Site::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Hidden Site',
        'slug' => 'hidden-site',
    ]);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('Every site in your personal space.')
        ->assertSee('Owned Site')
        ->assertDontSee('Hidden Site')
        ->assertDontSee('other-owner@example.com');
});

test('a customer with no sites is welcomed with the new site and migrate routes', function (): void {
    $user = User::factory()->create(['name' => 'Sam Rivers']);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-first-visit', false)
        ->assertSee("Welcome, Sam. Let's get your first site running.")
        ->assertSee('Start a new site')
        ->assertSee(route('sites.create'), false)
        ->assertSee('Migrate a site')
        ->assertSee(route('sites.migrate'), false)
        ->assertDontSee('Every site in');
});

test('a customer with sites does not see the first visit welcome', function (): void {
    $user = User::factory()->create();
    Site::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertDontSee('data-first-visit', false);
});

test('a site whose newest production deployment failed counts as needing you and is listed first', function (): void {
    $user = User::factory()->create();
    $healthy = Site::factory()->for($user)->create(['status' => 'active', 'name' => 'Healthy site']);
    $broken = Site::factory()->for($user)->create(['status' => 'active', 'name' => 'Broken site']);
    $production = Environment::factory()->for($broken)->create(['type' => 'production', 'slug' => 'main']);
    Deployment::create(['site_id' => $broken->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'abc1234', 'trigger' => 'manual', 'steps' => [], 'status' => 'failed']);

    $this->actingAs($user)->get(route('sites.index'))->assertOk()
        ->assertSee('1 needs you')
        ->assertSeeInOrder(['data-site-card="' . $broken->slug . '"', 'data-site-card="' . $healthy->slug . '"'], false);
});
