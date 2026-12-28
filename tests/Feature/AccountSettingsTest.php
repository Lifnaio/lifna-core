<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

test('user can update their name without a password', function (): void {
    $user = User::factory()->create([
        'name' => 'Old Name',
        'email' => 'old@example.com',
    ]);

    $this->actingAs($user)
        ->patch(route('account.profile.update'), [
            'name' => 'New Name',
            'email' => 'old@example.com',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $user->refresh();

    expect($user->name)->toBe('New Name');
    expect($user->email)->toBe('old@example.com');
});

test('account password form shows a strength indicator', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('account.show', ['tab' => 'security']))
        ->assertOk()
        ->assertSee('data-password-strength', false)
        ->assertSee('12 or more characters')
        ->assertSee('Upper and lower case')
        ->assertSee('A number')
        ->assertSee('A symbol');
});

test('user email must be unique', function (): void {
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

test('user can update their password with current password', function (): void {
    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->patch(route('account.password.update'), [
            'current_password' => 'current-password',
            'password' => 'New-secure-password1!',
            'password_confirmation' => 'New-secure-password1!',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Hash::check('New-secure-password1!', $user->fresh()->password))->toBeTrue();
});

test('user cannot update password with wrong current password', function (): void {
    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->patch(route('account.password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'New-secure-password1!',
            'password_confirmation' => 'New-secure-password1!',
        ])
        ->assertSessionHasErrors(['current_password']);

    expect(Hash::check('current-password', $user->fresh()->password))->toBeTrue();
});

test('user cannot update password to a weak password', function (): void {
    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->patch(route('account.password.update'), [
            'current_password' => 'current-password',
            'password' => 'weak-password',
            'password_confirmation' => 'weak-password',
        ])
        ->assertSessionHasErrors(['password']);

    expect(Hash::check('current-password', $user->fresh()->password))->toBeTrue();
});

test('user can start GitHub connection', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('github.connect'));

    $response->assertRedirect();

    $location = $response->headers->get('Location');
    expect(str_starts_with((string) $location, 'https://github.com/login/oauth/authorize?'))->toBeTrue()
        ->and($location)->toContain('client_id=client-id')
        ->and($location)->toContain('redirect_uri=https%3A%2F%2Flifna.ddev.site%2Fgithub%2Fcallback')
        ->and($location)->toContain('scope=repo+admin%3Arepo_hook+read%3Auser+user%3Aemail')
        ->and(session('github_oauth_state'))->not->toBeEmpty();
});

test('user can start GitHub connection from site creation', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('github.connect', ['return_to' => 'sites.create']));

    $response->assertRedirect();

    expect(session('github_oauth_state'))->not->toBeEmpty()
        ->and(session('github_oauth_return_to'))->toBe('sites.create');
});

test('GitHub callback stores encrypted connection token', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_connected_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat'], 200),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['github_oauth_state' => 'known-state'])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('account.show'))
        ->assertSessionHas('success', 'GitHub connected.');

    $user->refresh();

    expect($user->github_id)->toBe('12345')
        ->and($user->github_username)->toBe('octocat')
        ->and($user->github_connected_at)->not->toBeNull()
        ->and($user->getGithubTokenDecrypted())->toBe('gho_connected_token')
        ->and(DB::table('users')->where('id', $user->id)->value('github_token'))->not->toBe('gho_connected_token');
});

test('GitHub callback cannot connect a GitHub account already linked to another user', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    $linkedUser = User::factory()->create([
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $linkedUser->github_token = 'gho_existing_token';
    $linkedUser->save();

    $otherUser = User::factory()->create([
        'github_id' => null,
        'github_username' => null,
    ]);

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_connected_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat'], 200),
    ]);

    $this->actingAs($otherUser)
        ->withSession(['github_oauth_state' => 'known-state'])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('account.show'))
        ->assertSessionHas('error', 'That GitHub account is already connected to another Lifna account. Sign in to that Lifna account or disconnect GitHub there first.');

    expect($otherUser->fresh()->github_id)->toBeNull()
        ->and($linkedUser->fresh()->github_id)->toBe('12345')
        ->and($linkedUser->fresh()->getGithubTokenDecrypted())->toBe('gho_existing_token');
});

test('database enforces one Lifna account per GitHub account', function (): void {
    User::factory()->create(['github_id' => '12345']);

    expect(fn () => User::factory()->create(['github_id' => '12345']))
        ->toThrow(QueryException::class);
});

test('GitHub callback returns to site creation when started there', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    config()->set('lifna.github.redirect_url', 'https://lifna.ddev.site/github/callback');

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_connected_token'], 200),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat'], 200),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([
            'github_oauth_state' => 'known-state',
            'github_oauth_return_to' => 'sites.create',
        ])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('sites.create'))
        ->assertSessionHas('success', 'GitHub connected.');

    expect($user->fresh()->hasGithubConnection())->toBeTrue();
});

test('user can disconnect GitHub', function (): void {
    $user = User::factory()->create([
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $user->github_token = 'gho_connected_token';
    $user->save();

    $this->actingAs($user)
        ->delete(route('github.disconnect'))
        ->assertRedirect(route('account.show'))
        ->assertSessionHas('success', 'GitHub disconnected.');

    $user->refresh();

    expect($user->hasGithubConnection())->toBeFalse()
        ->and($user->github_id)->toBeNull()
        ->and($user->github_username)->toBeNull()
        ->and($user->getGithubTokenDecrypted())->toBeNull()
        ->and($user->github_connected_at)->toBeNull();
});

test('the account page groups its settings into four tabs', function (): void {
    $user = User::factory()->create(['name' => 'Tab Person']);

    $this->actingAs($user)->get(route('account.show'))
        ->assertOk()
        ->assertSee('data-account-tab="profile"', false)
        ->assertSee('Sign-in and security')
        ->assertSee('Connected apps')
        ->assertSee('Privacy and data')
        ->assertSee('Tab Person');

    $this->actingAs($user)->get(route('account.show', ['tab' => 'security']))
        ->assertOk()
        ->assertSee('data-lifna-open="change-password"', false)
        ->assertSee('data-lifna-open="two-factor-codes"', false);

    $this->actingAs($user)->get(route('account.show', ['tab' => 'connected']))
        ->assertOk()
        ->assertSee('data-connected-github', false)
        ->assertSee('No computers are signed in.');

    $this->actingAs($user)->get(route('account.show', ['tab' => 'privacy']))
        ->assertOk()
        ->assertSee('data-lifna-open="delete-account"', false)
        ->assertSee('DELETE MY ACCOUNT');

    $this->actingAs($user)->get(route('account.show', ['tab' => 'nonsense']))
        ->assertOk()
        ->assertSee('data-account-tab="profile"', false);
});

test('a failed password change reopens its dialog', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('account.show', ['tab' => 'security']))
        ->patch(route('account.password.update'), ['_form' => 'password', 'current_password' => 'wrong', 'password' => 'x', 'password_confirmation' => 'x'])
        ->assertRedirect(route('account.show', ['tab' => 'security']));

    $this->actingAs($user)->get(route('account.show', ['tab' => 'security']))
        ->assertOk()
        ->assertSee("getElementById('change-password')", false);
});
