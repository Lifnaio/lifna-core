<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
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

test('super-admin command can create the account and prints a password that signs in', function (): void {
    Artisan::call('lifna:super-admin', ['email' => 'New.Admin@Example.com', '--create' => true, '--name' => 'Preview Admin']);
    $output = Artisan::output();

    $user = User::query()->where('email', 'new.admin@example.com')->firstOrFail();
    $found = preg_match('/^Password: (\S{24})$/m', $output, $match);

    expect($found)->toBe(1)
        ->and($user->name)->toBe('Preview Admin')
        ->and($user->isAdmin())->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check($match[1] ?? '', (string) $user->password))->toBeTrue();
});

test('super-admin command with create leaves an existing account and its password alone', function (): void {
    $user = User::factory()->create(['email' => 'existing@example.com']);
    $hash = $user->password;

    $this->artisan('lifna:super-admin', ['email' => 'existing@example.com', '--create' => true])
        ->doesntExpectOutputToContain('Password:')
        ->assertSuccessful();

    expect($user->fresh()?->password)->toBe($hash)->and(User::query()->count())->toBe(1);
});

test('super-admin command with create refuses something that is not an email address', function (): void {
    $this->artisan('lifna:super-admin', ['email' => 'not-an-address', '--create' => true])->assertFailed();

    expect(User::query()->count())->toBe(0);
});
