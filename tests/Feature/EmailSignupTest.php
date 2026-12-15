<?php

use App\Models\User;
use App\Notifications\AccountExistsNotification;
use App\Notifications\EmailSignupLinkNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
});

function signupLink(string $email = 'jane@example.com', string $name = 'Jane Dev'): string
{
    return URL::temporarySignedRoute('register.complete', now()->addHour(), ['email' => $email, 'name' => $name]);
}

test('register page offers email signup without github configured', function (): void {
    config()->set('lifna.github.client_id');

    $this->get(route('register'))
        ->assertOk()
        ->assertSee('Email me a sign-up link')
        ->assertDontSee('Continue with GitHub');
});

test('signing up by email sends a link and does not create the account yet', function (): void {
    Notification::fake();

    $this->post(route('register.post'), ['name' => 'Jane Dev', 'email' => 'Jane@Example.com', 'terms_accepted' => '1'])
        ->assertRedirect(route('register.sent'));

    expect(User::where('email', 'jane@example.com')->exists())->toBeFalse();

    Notification::assertSentTo(new AnonymousNotifiable, EmailSignupLinkNotification::class,
        fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'jane@example.com');

    $this->get(route('register.sent'))->assertSee('jane@example.com');
});

test('signing up requires accepting the terms', function (): void {
    Notification::fake();

    $this->post(route('register.post'), ['name' => 'Jane Dev', 'email' => 'jane@example.com'])
        ->assertSessionHasErrors('terms_accepted');

    Notification::assertNothingSent();
});

test('signing up with an existing email emails the owner instead and looks the same', function (): void {
    Notification::fake();
    User::factory()->create(['email' => 'jane@example.com']);

    $this->post(route('register.post'), ['name' => 'Jane Dev', 'email' => 'jane@example.com', 'terms_accepted' => '1'])
        ->assertRedirect(route('register.sent'));

    Notification::assertSentTo(new AnonymousNotifiable, AccountExistsNotification::class);
    Notification::assertNotSentTo(new AnonymousNotifiable, EmailSignupLinkNotification::class);
});

test('the emailed link lets the person choose a password and creates a verified account', function (): void {
    $link = signupLink();

    $this->get($link)->assertOk()->assertSee('Choose a password')->assertSee('jane@example.com');

    $this->post($link, ['name' => 'Jane Dev', 'password' => 'Correct-Horse-9-Battery', 'password_confirmation' => 'Correct-Horse-9-Battery'])
        ->assertRedirect(route('dashboard'));

    $user = User::where('email', 'jane@example.com')->firstOrFail();

    expect($user->email_verified_at)->not->toBeNull()
        ->and($user->terms_accepted_at)->not->toBeNull()
        ->and($user->hasRole('customer'))->toBeTrue();
    $this->assertAuthenticatedAs($user);
});

test('the signup link rejects weak passwords', function (): void {
    $this->post(signupLink(), ['name' => 'Jane Dev', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrors('password');

    expect(User::where('email', 'jane@example.com')->exists())->toBeFalse();
});

test('a tampered or expired signup link is refused', function (): void {
    $this->get(signupLink() . 'x')->assertForbidden();

    $expired = URL::temporarySignedRoute('register.complete', now()->subMinute(), ['email' => 'jane@example.com', 'name' => 'Jane']);
    $this->post($expired, ['name' => 'Jane', 'password' => 'Correct-Horse-9-Battery', 'password_confirmation' => 'Correct-Horse-9-Battery'])
        ->assertForbidden();

    expect(User::where('email', 'jane@example.com')->exists())->toBeFalse();
});

test('a signup link for an email that already has an account goes to sign in', function (): void {
    User::factory()->create(['email' => 'jane@example.com']);

    $this->post(signupLink(), ['name' => 'Jane', 'password' => 'Correct-Horse-9-Battery', 'password_confirmation' => 'Correct-Horse-9-Battery'])
        ->assertRedirect(route('login'));

    expect(User::where('email', 'jane@example.com')->count())->toBe(1);
});
