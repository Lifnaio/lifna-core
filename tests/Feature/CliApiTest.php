<?php

use App\Models\Agency;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\ShellSession;
use App\Models\Site;
use App\Models\User;
use App\Services\CliDeviceAuthService;
use App\Services\LocalAccessTokenService;
use App\Services\ShellTokenService;

beforeEach(function (): void {
    config()->set('lifna.shell.token_secret', 'cli-test-secret');
    config()->set('lifna.shell.webhook_secret', 'cli-webhook-secret');
    config()->set('lifna.shell.broker_ws_url', 'wss://lifna.test/shell');
    config()->set('lifna.cli.min_version', '0.1.0');
    $this->user = User::factory()->create(['account_type' => 'customer']);
    $this->site = Site::factory()->for($this->user)->create(['slug' => 'acme']);
    $this->env = Environment::factory()->for($this->site)->create(['slug' => 'main', 'status' => 'active']);
});

function cliToken(User $user, array $abilities = LocalAccessTokenService::CLI_ABILITIES): string
{
    [, $plain] = app(LocalAccessTokenService::class)->issue($user, null, null, 'Lifna CLI on test', $abilities, now()->addDay());

    return $plain;
}

test('version endpoint reports the minimum supported CLI version', function (): void {
    $this->getJson(route('api.cli.version'))
        ->assertOk()
        ->assertJson(['api' => 'v1', 'min_version' => '0.1.0']);
});

test('device login issues a token only after the user approves in the browser', function (): void {
    $begin = $this->postJson(route('api.cli.auth.device'), ['client_name' => 'laptop'])
        ->assertOk()
        ->assertJsonStructure(['device_code', 'user_code', 'verification_uri', 'verification_uri_complete', 'interval', 'expires_in'])
        ->json();

    $this->postJson(route('api.cli.auth.token'), ['device_code' => $begin['device_code']])
        ->assertOk()
        ->assertJson(['status' => 'pending']);

    $this->actingAs($this->user)
        ->get(route('cli.authorize', ['code' => $begin['user_code']]))
        ->assertOk()
        ->assertSee('laptop')
        ->assertSee('Approve');

    $this->actingAs($this->user)
        ->post(route('cli.authorize.decide'), ['code' => strtolower(str_replace('-', '', $begin['user_code'])), 'decision' => 'approve'])
        ->assertRedirect(route('cli.authorize'));

    $collected = $this->postJson(route('api.cli.auth.token'), ['device_code' => $begin['device_code']])
        ->assertOk()
        ->assertJson(['status' => 'approved'])
        ->json();

    expect($collected['token'])->toStartWith('lft_');

    $token = LocalAccessToken::sole();
    expect($token->user_id)->toBe($this->user->id)
        ->and($token->site_id)->toBeNull()
        ->and($token->name)->toBe('Lifna CLI on laptop')
        ->and($token->abilities)->toEqualCanonicalizing(LocalAccessTokenService::CLI_ABILITIES)
        ->and($token->token_hash)->not->toBe($collected['token']);

    // The device code is single-use.
    $this->postJson(route('api.cli.auth.token'), ['device_code' => $begin['device_code']])
        ->assertStatus(410)
        ->assertJson(['status' => 'expired']);
});

test('denied device login never issues a token', function (): void {
    $begin = app(CliDeviceAuthService::class)->begin('laptop');

    $this->actingAs($this->user)
        ->post(route('cli.authorize.decide'), ['code' => $begin['user_code'], 'decision' => 'deny'])
        ->assertRedirect();

    $this->postJson(route('api.cli.auth.token'), ['device_code' => $begin['device_code']])
        ->assertStatus(410)
        ->assertJson(['status' => 'denied']);

    expect(LocalAccessToken::count())->toBe(0);
});

test('unknown device codes are rejected on the approval page', function (): void {
    $this->actingAs($this->user)
        ->post(route('cli.authorize.decide'), ['code' => 'BBBB-CCCC', 'decision' => 'approve'])
        ->assertSessionHasErrors('code');
});

test('cli endpoints require a valid token', function (): void {
    $this->getJson(route('api.cli.me'))->assertUnauthorized();
    $this->withToken('lft_nope')->getJson(route('api.cli.me'))->assertUnauthorized();

    $plain = cliToken($this->user);
    LocalAccessToken::query()->update(['revoked_at' => now()]);
    $this->withToken($plain)->getJson(route('api.cli.me'))->assertUnauthorized();
});

test('site-scoped DDEV tokens cannot use the CLI API', function (): void {
    [, $plain] = app(LocalAccessTokenService::class)->issue($this->user, $this->site, $this->env, 'DDEV main', ['pull', 'push']);

    $this->withToken($plain)->getJson(route('api.cli.sites.index'))->assertUnauthorized();
});

test('blocked users cannot use the CLI', function (): void {
    $plain = cliToken($this->user);
    $this->user->forceFill(['blocked_at' => now()])->save();

    $this->withToken($plain)->getJson(route('api.cli.me'))->assertForbidden();
});

test('sites list shows owned and agency sites with their environments', function (): void {
    $agency = Agency::factory()->create();
    $agency->members()->attach($this->user->id, ['role' => 'member']);
    $agencySite = Site::factory()->create(['slug' => 'agency-site', 'agency_id' => $agency->id]);
    Site::factory()->create(['slug' => 'someone-else']);

    $response = $this->withToken(cliToken($this->user))
        ->getJson(route('api.cli.sites.index'))
        ->assertOk();

    expect(collect($response->json('sites'))->pluck('slug')->all())->toBe(['acme', 'agency-site'])
        ->and($response->json('sites.0.environments.0.slug'))->toBe('main');
});

test('site detail requires view permission', function (): void {
    $other = Site::factory()->create(['slug' => 'private-site']);

    $this->withToken(cliToken($this->user))
        ->getJson(route('api.cli.sites.show', 'private-site'))
        ->assertForbidden();

    $this->withToken(cliToken($this->user))
        ->getJson(route('api.cli.sites.show', 'acme'))
        ->assertOk()
        ->assertJsonPath('site.slug', 'acme');
});

test('cli shell mints a broker token for an interactive shell', function (): void {
    $response = $this->withToken(cliToken($this->user))
        ->postJson(route('api.cli.environments.shell', ['acme', 'main']))
        ->assertOk()
        ->assertJsonPath('ws_url', 'wss://lifna.test/shell');

    $payload = app(ShellTokenService::class)->verify($response->json('token'));
    expect($payload['env'])->toBe($this->env->id)
        ->and($payload)->not->toHaveKey('cmd')
        ->and($payload)->not->toHaveKey('tty');

    $session = ShellSession::sole();
    expect($session->user_id)->toBe($this->user->id)
        ->and($session->action->message)->toContain('Lifna CLI');
});

test('cli exec signs the command into the token and redacts it in the activity log', function (): void {
    $response = $this->withToken(cliToken($this->user))
        ->postJson(route('api.cli.environments.shell', ['acme', 'main']), [
            'command' => ['drush', 'upwd', 'admin', '--password=hunter2hunter2'],
            'tty' => false,
        ])
        ->assertOk();

    $payload = app(ShellTokenService::class)->verify($response->json('token'));
    expect($payload['cmd'])->toBe(['drush', 'upwd', 'admin', '--password=hunter2hunter2'])
        ->and($payload['tty'])->toBeFalse();

    $message = ShellSession::sole()->action->message;
    expect($message)->toContain('drush upwd admin')
        ->and($message)->not->toContain('hunter2hunter2');
});

test('cli shell requires update permission on the site', function (): void {
    $agency = Agency::factory()->create();
    $agency->members()->attach($this->user->id, ['role' => 'member']);
    $site = Site::factory()->create(['slug' => 'read-only', 'agency_id' => $agency->id]);
    Environment::factory()->for($site)->create(['slug' => 'main']);

    $this->withToken(cliToken($this->user))
        ->postJson(route('api.cli.environments.shell', ['read-only', 'main']))
        ->assertForbidden();

    expect(ShellSession::count())->toBe(0);
});

test('cli shell requires the shell ability', function (): void {
    $this->withToken(cliToken($this->user, ['read']))
        ->postJson(route('api.cli.environments.shell', ['acme', 'main']))
        ->assertForbidden();
});

test('logout revokes the current token', function (): void {
    $plain = cliToken($this->user);

    $this->withToken($plain)->deleteJson(route('api.cli.auth.logout'))->assertOk();

    expect(LocalAccessToken::sole()->revoked_at)->not->toBeNull();
    $this->withToken($plain)->getJson(route('api.cli.me'))->assertUnauthorized();
});

test('account page lists CLI sign-ins and lets the user revoke them', function (): void {
    cliToken($this->user);
    $token = LocalAccessToken::sole();

    $this->actingAs($this->user)
        ->get(route('account.show', ['tab' => 'connected']))
        ->assertOk()
        ->assertSee('Lifna CLI on test');

    $this->actingAs($this->user)
        ->delete(route('account.cli-tokens.destroy', $token))
        ->assertRedirect();

    expect($token->fresh()->revoked_at)->not->toBeNull();
});

test('users cannot revoke another user\'s CLI sign-in', function (): void {
    cliToken(User::factory()->create());

    $this->actingAs($this->user)
        ->delete(route('account.cli-tokens.destroy', LocalAccessToken::sole()))
        ->assertNotFound();
});

test('unknown sites and environments get a helpful error', function (): void {
    $plain = cliToken($this->user);

    $this->withToken($plain)
        ->postJson(route('api.cli.environments.shell', ['acme', 'env']))
        ->assertNotFound()
        ->assertJsonPath('error', 'No environment `env` on acme. Try: acme.main.');

    $this->withToken($plain)
        ->getJson(route('api.cli.sites.show', 'nope'))
        ->assertNotFound()
        ->assertJsonPath('error', 'No site `nope`. Run `lifna sites` to list yours.');
});
