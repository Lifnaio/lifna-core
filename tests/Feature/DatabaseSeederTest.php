<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;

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
