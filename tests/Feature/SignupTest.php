<?php

use App\Models\Agency;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'agency', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

test('customer can sign up', function () {
    $response = $this->post(route('register.post'), [
        'name' => 'Jane Dev',
        'email' => 'jane@example.com',
        'password' => 'password123!',
        'password_confirmation' => 'password123!',
        'account_type' => 'customer',
        'terms_accepted' => '1',
        'privacy_accepted' => '1',
    ]);

    $response->assertRedirect(route('dashboard'));

    $user = User::where('email', 'jane@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->account_type)->toBe('customer');
    expect($user->terms_accepted_at)->not->toBeNull();
    expect($user->privacy_accepted_at)->not->toBeNull();
    expect($user->hasRole('customer'))->toBeTrue();
});

test('agency can sign up and agency record is created', function () {
    $response = $this->post(route('register.post'), [
        'name' => 'Agency Owner',
        'email' => 'owner@agency.com',
        'password' => 'password123!',
        'password_confirmation' => 'password123!',
        'account_type' => 'agency',
        'company_name' => 'My Agency Ltd',
        'terms_accepted' => '1',
        'privacy_accepted' => '1',
    ]);

    $response->assertRedirect(route('dashboard'));

    $user = User::where('email', 'owner@agency.com')->first();
    expect($user->account_type)->toBe('agency');
    expect($user->hasRole('agency'))->toBeTrue();

    $agency = Agency::where('owner_id', $user->id)->first();
    expect($agency)->not->toBeNull();
    expect($agency->name)->toBe('My Agency Ltd');
});

test('signup requires terms acceptance', function () {
    $response = $this->post(route('register.post'), [
        'name' => 'Jane',
        'email' => 'jane2@example.com',
        'password' => 'password123!',
        'password_confirmation' => 'password123!',
        'account_type' => 'customer',
        'terms_accepted' => '0',
        'privacy_accepted' => '1',
    ]);

    $response->assertSessionHasErrors('terms_accepted');
});
