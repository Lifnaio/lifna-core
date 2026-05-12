<?php

use App\Models\InterestRegistration;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'agency', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

test('login remains accessible', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Sign in to Lifna')
        ->assertSee('Register interest');
});

test('public register route redirects to interest form', function () {
    $this->get(route('register'))
        ->assertRedirect(route('interest.create'));
});

test('marketing page promotes interest instead of public signup', function () {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('Register interest')
        ->assertDontSee('Start free');
});

test('public signup post is disabled and does not create a user', function () {
    $response = $this->post(route('register.post'), [
        'name' => 'Jane Dev',
        'email' => 'jane@example.com',
        'password' => 'password123!',
        'password_confirmation' => 'password123!',
        'account_type' => 'customer',
        'terms_accepted' => '1',
        'privacy_accepted' => '1',
    ]);

    $response->assertRedirect(route('interest.create'));

    expect(User::where('email', 'jane@example.com')->exists())->toBeFalse();
});

test('interest form saves a lead', function () {
    $response = $this->post(route('interest.store'), [
        'name' => 'Agency Owner',
        'email' => 'owner@example.com',
        'company' => 'Example Studio',
        'account_type' => 'agency',
        'message' => 'We host a dozen small Drupal sites.',
    ]);

    $response->assertRedirect(route('interest.thanks'));

    $registration = InterestRegistration::where('email', 'owner@example.com')->first();
    expect($registration)->not->toBeNull();
    expect($registration->name)->toBe('Agency Owner');
    expect($registration->company)->toBe('Example Studio');
    expect($registration->account_type)->toBe('agency');
});

test('interest form validates required fields', function () {
    $this->post(route('interest.store'), [
        'name' => '',
        'email' => 'not-an-email',
        'account_type' => 'maybe',
        'message' => str_repeat('x', 2001),
    ])->assertSessionHasErrors(['name', 'email', 'account_type', 'message']);
});

test('admin can view interest registrations', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    InterestRegistration::create([
        'name' => 'Interested Person',
        'email' => 'lead@example.com',
        'company' => 'Lead Co',
        'account_type' => 'customer',
        'message' => 'Please invite me.',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.interest'))
        ->assertOk()
        ->assertSee('Interested Person')
        ->assertSee('lead@example.com')
        ->assertSee('Lead Co');
});

test('non-admin cannot view interest registrations', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('admin.interest'))
        ->assertForbidden();
});
