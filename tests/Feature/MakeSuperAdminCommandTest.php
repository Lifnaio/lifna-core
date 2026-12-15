<?php

use App\Models\User;
use Spatie\Permission\Models\Role;

test('super-admin command gives an existing account the admin role and keeps its other roles', function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $user = User::factory()->create(['email' => 'chris@example.com']);
    $user->assignRole('customer');

    $this->artisan('lifna:super-admin', ['email' => 'Chris@Example.com'])
        ->expectsOutputToContain('chris@example.com is now an admin')
        ->assertSuccessful();

    $user->refresh();
    expect($user->isAdmin())->toBeTrue()
        ->and($user->hasRole('customer'))->toBeTrue();
});

test('super-admin command fails for an unknown email', function (): void {
    $this->artisan('lifna:super-admin', ['email' => 'nobody@example.com'])
        ->expectsOutputToContain('Sign up with that address first')
        ->assertFailed();

    expect(User::where('email', 'nobody@example.com')->exists())->toBeFalse();
});

test('super-admin command is safe to run twice', function (): void {
    $user = User::factory()->create(['email' => 'chris@example.com']);

    $this->artisan('lifna:super-admin', ['email' => 'chris@example.com'])->assertSuccessful();
    $this->artisan('lifna:super-admin', ['email' => 'chris@example.com'])
        ->expectsOutputToContain('already an admin')
        ->assertSuccessful();

    expect($user->refresh()->roles()->where('name', 'admin')->count())->toBe(1);
});
