<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('signing in on several devices at one address does not use up the sign-in limit', function (): void {
    $user = User::factory()->create(['password' => Hash::make('Current-password1!')]);

    foreach (range(1, 4) as $device) {
        $this->post(route('login.post'), ['email' => $user->email, 'password' => 'Current-password1!'])->assertRedirect(route('two-factor.challenge'));
        $this->post(route('two-factor.challenge.store'), ['code' => '000000'])->assertRedirect();
    }
});

test('a command line waiting for approval does not block signing in from the same address', function (): void {
    foreach (range(1, 12) as $poll) {
        $this->postJson(route('api.cli.auth.token'), ['device_code' => 'waiting']);
    }

    $this->post(route('login.post'), ['email' => 'nobody@acme.example', 'password' => 'wrong'])->assertRedirect();
    $this->get(route('github.connect'))->assertRedirect();
});

test('password guesses are still limited', function (): void {
    foreach (range(1, 5) as $attempt) {
        $this->post(route('login.post'), ['email' => 'nobody@acme.example', 'password' => 'wrong'])->assertRedirect();
    }

    $this->post(route('login.post'), ['email' => 'nobody@acme.example', 'password' => 'wrong'])->assertTooManyRequests();
});

test('current password guesses share one limit across the account forms', function (): void {
    $this->actingAs(User::factory()->create());
    foreach (range(1, 3) as $attempt) {
        $this->patch(route('account.password.update'), ['current_password' => 'wrong'])->assertRedirect();
        $this->delete(route('account.two-factor.destroy'), ['current_password' => 'wrong'])->assertRedirect();
    }

    $this->post(route('account.two-factor.recovery-codes.regenerate'), ['current_password' => 'wrong'])->assertTooManyRequests();
});

test('people at one address do not share a limit once signed in', function (): void {
    $this->actingAs(User::factory()->create());
    foreach (range(1, 10) as $attempt) {
        $this->get(route('github.connect'))->assertRedirect();
    }
    $this->get(route('github.connect'))->assertTooManyRequests();

    $this->actingAs(User::factory()->create())->get(route('github.connect'))->assertRedirect();
});
