<?php

use App\Models\Site;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

test('database seeder does not create admin with legacy password fallback', function (): void {
    config()->set('lifna.admin.email', 'admin@lifna.io');
    config()->set('lifna.admin.password');

    $this->seed(DatabaseSeeder::class);

    $admin = User::where('email', 'admin@lifna.io')->firstOrFail();

    expect($admin->hasRole('admin'))->toBeTrue()
        ->and(Hash::check('Local-admin-password1!', $admin->password))->toBeTrue()
        ->and(Hash::check('password', $admin->password))->toBeFalse();
});

test('database seeder refuses legacy admin password in production', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    config()->set('lifna.admin.password', 'password');

    app(DatabaseSeeder::class)->run();
})->throws(RuntimeException::class, 'Set ADMIN_PASSWORD to a strong value before seeding production.');

test('database seeder creates only roles and the admin in production', function (): void {
    app()->detectEnvironment(fn (): string => 'production');
    config()->set('lifna.admin.email', 'admin@example.org');
    config()->set('lifna.admin.password', 'A-strong-admin-password-1');

    app(DatabaseSeeder::class)->run();

    expect(User::pluck('email')->all())->toBe(['admin@example.org'])
        ->and(Site::count())->toBe(0)
        ->and(Role::pluck('name')->sort()->values()->all())->toBe(['admin', 'agency', 'customer']);
});

test('database seeder still creates the demo accounts locally', function (): void {
    config()->set('lifna.admin.password');

    $this->seed(DatabaseSeeder::class);

    expect(User::where('email', 'demo@example.com')->exists())->toBeTrue()
        ->and(User::where('email', 'agency@example.com')->exists())->toBeTrue();
});
