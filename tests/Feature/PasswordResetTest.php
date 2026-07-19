<?php

use App\Models\User;
use App\Notifications\QueuedResetPasswordNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

test('login form shows a reset password link', function (): void {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Reset password')
        ->assertSee(route('password.request'), false);
});

test('guest can request a one-time password reset link', function (): void {
    Notification::fake();

    $user = User::factory()->create(['email' => 'reset-me@example.com']);

    $this->post(route('password.email'), [
        'email' => 'reset-me@example.com',
    ])
        ->assertSessionHas('success');

    Notification::assertSentTo($user, QueuedResetPasswordNotification::class, fn ($notification): bool => $notification instanceof ShouldQueue);
});

test('guest can reset their password with a one-time link', function (): void {
    Notification::fake();

    $user = User::factory()->create([
        'email' => 'reset-me@example.com',
        'password' => Hash::make('Old-password1!'),
    ]);

    $this->post(route('password.email'), [
        'email' => 'reset-me@example.com',
    ])->assertSessionHas('success');

    $token = null;
    Notification::assertSentTo($user, QueuedResetPasswordNotification::class, function (QueuedResetPasswordNotification $notification) use (&$token): true {
        $token = $notification->token;

        return true;
    });

    $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
        ->assertOk()
        ->assertSee('Choose a new password')
        ->assertSee($user->email);

    $this->post(route('password.store'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'New-secure-password1!',
        'password_confirmation' => 'New-secure-password1!',
    ])
        ->assertRedirect(route('login'))
        ->assertSessionHas('success');

    $user->refresh();

    expect(Hash::check('New-secure-password1!', $user->password))->toBeTrue();
    expect(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeFalse();

    $this->post(route('password.store'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'Another-secure-password1!',
        'password_confirmation' => 'Another-secure-password1!',
    ])
        ->assertSessionHasErrors('email');

    expect(Hash::check('Another-secure-password1!', $user->fresh()->password))->toBeFalse();
});
