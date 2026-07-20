<?php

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
        ->assertSee('<th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">User</th>', false)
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
        ->assertSee('Drupal sites you manage on Lifna.')
        ->assertSee('Owned Site')
        ->assertDontSee('Hidden Site')
        ->assertDontSee('other-owner@example.com');
});
