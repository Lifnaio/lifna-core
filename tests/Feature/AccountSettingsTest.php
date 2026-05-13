<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('user can update their account email and name', function () {
    $user = User::factory()->create([
        'name' => 'Old Name',
        'email' => 'old@example.com',
    ]);

    $this->actingAs($user)
        ->patch(route('account.profile.update'), [
            'name' => 'New Name',
            'email' => 'new@example.com',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $user->refresh();

    expect($user->name)->toBe('New Name');
    expect($user->email)->toBe('new@example.com');
});

test('user email must be unique', function () {
    User::factory()->create(['email' => 'taken@example.com']);
    $user = User::factory()->create(['email' => 'current@example.com']);

    $this->actingAs($user)
        ->patch(route('account.profile.update'), [
            'name' => 'Current User',
            'email' => 'taken@example.com',
        ])
        ->assertSessionHasErrors(['email']);

    expect($user->fresh()->email)->toBe('current@example.com');
});

test('user can update their password with current password', function () {
    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->patch(route('account.password.update'), [
            'current_password' => 'current-password',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Hash::check('new-secure-password', $user->fresh()->password))->toBeTrue();
});

test('user cannot update password with wrong current password', function () {
    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->patch(route('account.password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])
        ->assertSessionHasErrors(['current_password']);

    expect(Hash::check('current-password', $user->fresh()->password))->toBeTrue();
});
