<?php

use App\Models\InterestRegistration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'agency', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

test('login remains accessible', function (): void {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('Sign in to Lifna')
        ->assertSee('Register interest');
});

test('public register route shows github signup', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');

    $this->get(route('register'))
        ->assertOk()
        ->assertSee('Create your Lifna account')
        ->assertSee('Continue with GitHub');
});

test('marketing page offers signup and interest', function (): void {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('Register interest')
        ->assertSee('Create an account')
        ->assertSee('href="' . route('register') . '"', false);
});

test('guest can start github registration', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    $response = $this->get(route('github.connect', ['return_to' => 'dashboard']));

    $response->assertRedirect();

    $location = $response->headers->get('Location');
    expect(str_starts_with((string) $location, 'https://github.com/login/oauth/authorize?'))->toBeTrue()
        ->and($location)->toContain('client_id=client-id')
        ->and($location)->toContain('scope=repo+admin%3Arepo_hook+read%3Auser+user%3Aemail')
        ->and(session('github_oauth_state'))->not->toBeEmpty()
        ->and(session('github_oauth_return_to'))->toBe('dashboard');
});

test('github callback creates a customer account and signs the user in', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_signup_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'name' => 'Mona Octocat', 'email' => null], 200),
        'https://api.github.com/user/emails' => Http::response([
            ['email' => 'mona@example.com', 'primary' => true, 'verified' => true],
        ], 200),
    ]);

    $this->withSession([
        'github_oauth_state' => 'known-state',
        'github_oauth_return_to' => 'dashboard',
    ])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', 'Lifna account created with GitHub.');

    $user = User::where('email', 'mona@example.com')->first();

    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('Mona Octocat')
        ->and($user->account_type)->toBe('customer')
        ->and($user->hasRole('customer'))->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->terms_accepted_at)->not->toBeNull()
        ->and($user->privacy_accepted_at)->not->toBeNull()
        ->and($user->github_id)->toBe('12345')
        ->and($user->github_username)->toBe('octocat')
        ->and($user->getGithubTokenDecrypted())->toBe('gho_signup_token')
        ->and(DB::table('users')->where('id', $user->id)->value('github_token'))->not->toBe('gho_signup_token');

    $this->assertAuthenticatedAs($user);
});

test('github callback signs in an existing user with the same verified email', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');

    $user = User::factory()->withoutTwoFactor()->create([
        'email' => 'mona@example.com',
        'github_id' => null,
    ]);

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_login_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'email' => null], 200),
        'https://api.github.com/user/emails' => Http::response([
            ['email' => 'mona@example.com', 'primary' => true, 'verified' => true],
        ], 200),
    ]);

    $this->withSession([
        'github_oauth_state' => 'known-state',
        'github_oauth_return_to' => 'dashboard',
    ])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', 'Signed in with GitHub.');

    expect(User::where('email', 'mona@example.com')->count())->toBe(1)
        ->and($user->fresh()->github_id)->toBe('12345')
        ->and($user->fresh()->getGithubTokenDecrypted())->toBe('gho_login_token');

    $this->assertAuthenticatedAs($user->fresh());
});

test('github callback uses a verified non primary email when primary email is unavailable', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_signup_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'name' => 'Mona Octocat', 'email' => null], 200),
        'https://api.github.com/user/emails' => Http::response([
            ['email' => 'hidden-primary@example.com', 'primary' => true, 'verified' => false],
            ['email' => 'mona@example.com', 'primary' => false, 'verified' => true],
        ], 200),
    ]);

    $this->withSession([
        'github_oauth_state' => 'known-state',
        'github_oauth_return_to' => 'dashboard',
    ])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', 'Lifna account created with GitHub.');

    $user = User::where('email', 'mona@example.com')->first();

    expect($user)->not->toBeNull()
        ->and($user->github_id)->toBe('12345')
        ->and($user->email_verified_at)->not->toBeNull();

    $this->assertAuthenticatedAs($user);
});

test('github callback signs in an existing github-linked user when emails are unavailable', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');

    $user = User::factory()->withoutTwoFactor()->create([
        'email' => 'mona@example.com',
        'github_id' => '12345',
        'github_username' => 'octocat',
    ]);

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_login_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'email' => null], 200),
    ]);

    $this->withSession([
        'github_oauth_state' => 'known-state',
        'github_oauth_return_to' => 'dashboard',
    ])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', 'Signed in with GitHub.');

    expect($user->fresh()->email)->toBe('mona@example.com')
        ->and($user->fresh()->getGithubTokenDecrypted())->toBe('gho_login_token');

    $this->assertAuthenticatedAs($user->fresh());
});

test('github callback asks existing users to connect github when emails are unavailable', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');

    User::factory()->create([
        'email' => 'mona@example.com',
    ]);

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_signup_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'name' => 'Mona Octocat', 'email' => null], 200),
        'https://api.github.com/user/emails' => Http::response([], 200),
    ]);

    $this->withSession([
        'github_oauth_state' => 'known-state',
        'github_oauth_return_to' => 'dashboard',
    ])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error', 'GitHub did not provide an email Lifna can match to your account. Sign in with email and password once, then connect GitHub from your account settings.');

    $this->assertGuest();
    expect(User::where('github_id', '12345')->exists())->toBeFalse();
});

test('github callback does not sign in blocked users', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');

    $user = User::factory()->create([
        'email' => 'blocked@example.com',
        'blocked_at' => now(),
    ]);

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_blocked_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'email' => null], 200),
        'https://api.github.com/user/emails' => Http::response([
            ['email' => 'blocked@example.com', 'primary' => true, 'verified' => true],
        ], 200),
    ]);

    $this->withSession(['github_oauth_state' => 'known-state'])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error', 'This account has been blocked. Please contact Lifna support.');

    $this->assertGuest();
    expect($user->fresh()->github_id)->toBeNull();
});

test('github registration fails when account identity is incomplete', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_no_email_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => null, 'email' => null], 200),
        'https://api.github.com/user/emails' => Http::response([], 200),
    ]);

    $this->withSession(['github_oauth_state' => 'known-state'])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error', 'GitHub did not provide an email Lifna can match to your account. Sign in with email and password once, then connect GitHub from your account settings.');

    $this->assertGuest();
    expect(User::where('github_id', '12345')->exists())->toBeFalse();
});

test('interest form saves a lead', function (): void {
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

test('interest form validates required fields', function (): void {
    $this->post(route('interest.store'), [
        'name' => '',
        'email' => 'not-an-email',
        'account_type' => 'maybe',
        'message' => str_repeat('x', 2001),
    ])->assertSessionHasErrors(['name', 'email', 'account_type', 'message']);
});

test('admin can view interest registrations', function (): void {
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

test('non-admin cannot view interest registrations', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('admin.interest'))
        ->assertForbidden();
});

test('GitHub sign-in from the sign-in page returns to the sites list', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    $this->get(route('github.connect', ['return_to' => 'sites.index']))->assertRedirect();

    expect(session('github_oauth_return_to'))->toBe('sites.index');
});
