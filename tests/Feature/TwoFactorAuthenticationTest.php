<?php

use App\Models\User;
use App\Services\CompromisedPasswordChecker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

function currentTwoFactorCode(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

function twoFactorUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'email' => 'jane@example.com',
        'password' => Hash::make('Correct-horse-battery-1'),
    ], $attributes));
}

function signInWithPassword($test, string $email = 'jane@example.com', array $extra = [])
{
    return $test->post(route('login.post'), array_merge([
        'email' => $email,
        'password' => 'Correct-horse-battery-1',
    ], $extra));
}

beforeEach(function (): void {
    app()->instance(CompromisedPasswordChecker::class, new class extends CompromisedPasswordChecker
    {
        public function isCompromised(string $password): bool
        {
            return $password === 'Breached-password-1';
        }
    });
});

test('a password sign-in stops at the two-factor challenge without signing in', function (): void {
    twoFactorUser();

    signInWithPassword($this)->assertRedirect(route('two-factor.challenge'));

    $this->assertGuest();
    $this->get(route('two-factor.challenge'))->assertOk()->assertSee('Authentication code')->assertSee('data-lifna-code-input', false)->assertSee('autocomplete="one-time-code"', false);
});

test('a valid authenticator code completes the sign-in', function (): void {
    $user = twoFactorUser();

    signInWithPassword($this, extra: ['remember' => 'on']);

    $this->post(route('two-factor.challenge.store'), ['code' => currentTwoFactorCode($user->getTwoFactorSecretDecrypted())])
        ->assertRedirect(route('sites.index'))
        ->assertCookie(auth()->guard()->getRecallerName());

    $this->assertAuthenticatedAs($user);
});

test('a wrong code is rejected', function (): void {
    twoFactorUser();

    signInWithPassword($this);

    $this->post(route('two-factor.challenge.store'), ['code' => '000000'])
        ->assertSessionHasErrors('code');

    $this->assertGuest();
});

test('the same code cannot be used twice', function (): void {
    $user = twoFactorUser();
    $code = currentTwoFactorCode($user->getTwoFactorSecretDecrypted());

    signInWithPassword($this);
    $this->post(route('two-factor.challenge.store'), ['code' => $code]);
    $this->assertAuthenticatedAs($user);

    $this->post(route('logout'));
    signInWithPassword($this);

    $this->post(route('two-factor.challenge.store'), ['code' => $code])
        ->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('a recovery code signs in once and is then used up', function (): void {
    $user = twoFactorUser();

    signInWithPassword($this);
    $this->post(route('two-factor.challenge.store'), ['recovery_code' => 'AAAAA-11111'])
        ->assertRedirect(route('sites.index'))
        ->assertSessionHas('warning', 'You signed in with a recovery code. You have 1 left.');

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->getTwoFactorRecoveryCodesDecrypted())->toBe(['bbbbb-22222']);

    $this->post(route('logout'));
    signInWithPassword($this);

    $this->post(route('two-factor.challenge.store'), ['recovery_code' => 'aaaaa-11111'])
        ->assertSessionHasErrors('recovery_code');
    $this->assertGuest();
});

test('the challenge expires after five minutes', function (): void {
    $user = twoFactorUser();

    signInWithPassword($this);
    $this->travel(6)->minutes();

    $this->post(route('two-factor.challenge.store'), ['code' => currentTwoFactorCode($user->getTwoFactorSecretDecrypted())])
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

test('a user blocked mid-challenge cannot finish signing in', function (): void {
    $user = twoFactorUser();

    signInWithPassword($this);
    $user->forceFill(['blocked_at' => now()])->save();

    $this->post(route('two-factor.challenge.store'), ['code' => currentTwoFactorCode($user->getTwoFactorSecretDecrypted())])
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

test('the challenge page needs a password sign-in first', function (): void {
    $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
    $this->post(route('two-factor.challenge.store'), ['code' => '123456'])->assertRedirect(route('login'));
});

test('a breached password still forces a password change after the challenge', function (): void {
    $user = twoFactorUser(['password' => Hash::make('Breached-password-1')]);

    $this->post(route('login.post'), ['email' => 'jane@example.com', 'password' => 'Breached-password-1'])
        ->assertRedirect(route('two-factor.challenge'));

    $this->post(route('two-factor.challenge.store'), ['code' => currentTwoFactorCode($user->getTwoFactorSecretDecrypted())])
        ->assertRedirect(route('account.password.required'))
        ->assertSessionHas('password_change_required', true);
});

test('signing in with GitHub stops at the challenge for accounts with two-factor', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    $user = twoFactorUser(['email' => 'mona@example.com']);

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_login_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'email' => null], 200),
        'https://api.github.com/user/emails' => Http::response([
            ['email' => 'mona@example.com', 'primary' => true, 'verified' => true],
        ], 200),
    ]);

    $this->withSession(['github_oauth_state' => 'known-state', 'github_oauth_return_to' => 'dashboard'])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('two-factor.challenge'));
    $this->assertGuest();

    $this->post(route('two-factor.challenge.store'), ['code' => currentTwoFactorCode($user->getTwoFactorSecretDecrypted())])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', 'Signed in with GitHub.');
    $this->assertAuthenticatedAs($user);
});

test('users without two-factor are sent to set it up and then back where they were going', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('sites.index'))
        ->assertRedirect(route('account.two-factor.setup'));

    $this->get(route('account.two-factor.setup'))
        ->assertOk()
        ->assertSee('Scan the QR code')
        ->assertSee('<svg', false);

    $secret = session('two_factor_setup_secret');

    $this->post(route('account.two-factor.confirm'), ['code' => currentTwoFactorCode($secret)])
        ->assertRedirect(route('account.two-factor.recovery-codes'));

    $user->refresh();
    expect($user->hasTwoFactorEnabled())->toBeTrue()
        ->and($user->getTwoFactorSecretDecrypted())->toBe($secret)
        ->and($user->getTwoFactorRecoveryCodesDecrypted())->toHaveCount(8)
        ->and(DB::table('users')->where('id', $user->id)->value('two_factor_secret'))->not->toContain($secret);

    $this->get(route('account.two-factor.recovery-codes'))
        ->assertOk()
        ->assertSee($user->getTwoFactorRecoveryCodesDecrypted()[0]);

    $this->get(route('account.two-factor.continue'))->assertRedirect(route('sites.index'));
    $this->get(route('sites.index'))->assertOk();
});

test('setup rejects a wrong code', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('account.two-factor.setup'));
    $this->post(route('account.two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');

    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

test('json requests from users without two-factor are refused', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->getJson(route('sites.index'))->assertForbidden();
});

test('enforcement can be switched off', function (): void {
    config()->set('lifna.two_factor.required', false);
    $user = User::factory()->withoutTwoFactor()->create();

    $this->actingAs($user)->get(route('sites.index'))->assertOk();
});

test('new recovery codes need the current password and replace the old ones', function (): void {
    $user = User::factory()->create(['password' => Hash::make('Correct-horse-battery-1')]);

    $this->actingAs($user)
        ->post(route('account.two-factor.recovery-codes.regenerate'), ['current_password' => 'wrong'])
        ->assertSessionHasErrors('current_password');
    expect($user->fresh()->getTwoFactorRecoveryCodesDecrypted())->toBe(['aaaaa-11111', 'bbbbb-22222']);

    $this->post(route('account.two-factor.recovery-codes.regenerate'), ['current_password' => 'Correct-horse-battery-1'])
        ->assertRedirect(route('account.two-factor.recovery-codes'));

    $codes = $user->fresh()->getTwoFactorRecoveryCodesDecrypted();
    expect($codes)->toHaveCount(8)->not->toContain('aaaaa-11111');
});

test('removing two-factor while it is required sends the user to set up a new phone', function (): void {
    $user = User::factory()->create(['password' => Hash::make('Correct-horse-battery-1')]);

    $this->actingAs($user)
        ->delete(route('account.two-factor.destroy'), ['current_password' => 'Correct-horse-battery-1'])
        ->assertRedirect(route('account.two-factor.setup'));

    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

test('two-factor can be turned off when it is not required', function (): void {
    config()->set('lifna.two_factor.required', false);
    $user = User::factory()->create(['password' => Hash::make('Correct-horse-battery-1')]);

    $this->actingAs($user)
        ->delete(route('account.two-factor.destroy'), ['current_password' => 'Correct-horse-battery-1'])
        ->assertRedirect(route('account.show'));

    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

test('the account page shows two-factor status', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('account.show', ['tab' => 'security']))
        ->assertOk()
        ->assertSee('Two-factor authentication')
        ->assertSee('2 recovery codes left');
});

test('admins can reset a locked-out user\'s two-factor', function (): void {
    Role::findOrCreate('admin');
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    $user = User::factory()->create();

    $this->actingAs($admin)->get(route('admin.users'))->assertOk()->assertSee('Reset two-factor');

    $this->post(route('admin.users.reset-two-factor', $user))
        ->assertRedirect(route('admin.users'));

    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($user->fresh()->getTwoFactorRecoveryCodesDecrypted())->toBe([]);
});

test('customers cannot reset someone else\'s two-factor', function (): void {
    $customer = User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($customer)->post(route('admin.users.reset-two-factor', $user))->assertForbidden();

    expect($user->fresh()->hasTwoFactorEnabled())->toBeTrue();
});
