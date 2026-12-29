<?php

use App\Enums\LocalConnectionState;
use App\Enums\TeamRole;
use App\Models\Action;
use App\Models\Agency;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Models\User;
use App\Services\DdevConnections;
use App\Services\LocalAccessTokenService;

/** @return array{0: User, 1: Site, 2: Environment, 3: Environment} */
function connectionSite(): array
{
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'acme', 'name' => 'Acme']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'main', 'status' => 'active']);
    $test = Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'name' => 'develop', 'status' => 'active']);

    return [$user, $site, $production, $test];
}

/** @return array{0: LocalAccessToken, 1: string} */
function connectionToken(User $user, Environment $environment, array $abilities = ['pull'], int $days = 30, string $name = 'Laptop'): array
{
    return app(LocalAccessTokenService::class)->issue($user, $environment->site, $environment, $name, $abilities, now()->addDays($days));
}

function connectionStatus(string $token, Environment $environment): Illuminate\Testing\TestResponse
{
    return test()->withToken($token)->getJson("/api/ddev/v1/sites/{$environment->site->slug}/environments/{$environment->slug}");
}

function connectionPage(Site $site, string $environment = 'develop', string $tab = 'ddev'): string
{
    return route('exports.create', [$site->slug, 'tab' => $tab, 'env' => $environment]);
}

test('a project is connected only once it has signed in', function (): void {
    [$user, $site, , $test] = connectionSite();
    [$token, $plain] = connectionToken($user, $test);
    $state = route('sites.local-access-tokens.show', [$site->slug, $token]);

    expect($token->connectionState())->toBe(LocalConnectionState::Unverified);
    $this->actingAs($user)->getJson($state)->assertOk()->assertExactJson(['state' => 'unverified']);
    $this->get(connectionPage($site))->assertOk()->assertSee('data-connection="unverified"', false)->assertSee('ddev lifna status')->assertDontSee('data-connection="verified"', false);

    connectionStatus($plain, $test)->assertOk();

    expect($token->fresh()->connectionState())->toBe(LocalConnectionState::Verified);
    $this->getJson($state)->assertExactJson(['state' => 'verified']);
    $this->get(connectionPage($site))->assertSee('data-connection="verified"', false)->assertSeeInOrder(['Connected', 'Pull from Test', 'Push to Test']);
});

test('a refused project is told why, and so is its owner', function (): void {
    [$user, $site, $production, $test] = connectionSite();
    [$token, $plain] = connectionToken($user, $test);

    connectionStatus($plain, $production)->assertUnauthorized()->assertJsonPath('message', 'This access token is for acme/develop, not acme/main.');
    expect($token->fresh()->connectionState())->toBe(LocalConnectionState::Failed);
    $this->actingAs($user)->get(connectionPage($site))->assertSee('data-connection="failed"', false)->assertSee('This access token is for acme/develop, not acme/main.');

    // Signing in properly ends it.
    connectionStatus($plain, $test)->assertOk();
    expect($token->fresh()->connectionState())->toBe(LocalConnectionState::Verified)->and($token->fresh()->failure_reason)->toBeNull();
});

test('expired and revoked tokens are refused with their own reason and stop at once', function (): void {
    [$user, , , $test] = connectionSite();
    [$expired, $expiredPlain] = connectionToken($user, $test, days: -1);
    [$revoked, $revokedPlain] = connectionToken($user, $test);
    connectionStatus($revokedPlain, $test)->assertOk();
    app(LocalAccessTokenService::class)->revoke($revoked);

    expect(connectionStatus($expiredPlain, $test)->assertUnauthorized()->json('message'))->toContain('expired on')
        ->and(connectionStatus($revokedPlain, $test)->assertUnauthorized()->json('message'))->toContain('was revoked')
        ->and(connectionStatus('lft_made_up', $test)->assertUnauthorized()->json('message'))->toBe('Invalid Lifna local access token.')
        ->and($expired->fresh()->connectionState())->toBe(LocalConnectionState::Expired)
        ->and($revoked->fresh()->connectionState())->toBe(LocalConnectionState::Revoked);
});

test('a new token can only pull until someone asks for more', function (): void {
    [$user, $site, , $test] = connectionSite();

    $this->actingAs($user)->post(route('sites.local-access-tokens.store', $site->slug), ['environment_id' => $test->id])->assertRedirect()->assertSessionHasNoErrors();

    $token = LocalAccessToken::query()->sole();
    expect($token->abilities)->toBe(['pull'])
        ->and((int) round(now()->diffInDays($token->expires_at)))->toBe(LocalAccessTokenService::DEFAULT_DAYS)
        ->and(Action::where('type', 'audit')->where('environment_id', $test->id)->sole()->message)->toContain('(pull)');
    $html = (string) $this->withSession(['local_access_token' => null])->get(connectionPage($site))->getContent();
    expect(preg_match('/<input[^>]*id="new-ability-(?:push|lifecycle)"[^>]*\schecked/', $html))->toBe(0);
});

test('a connected project can be allowed to push without a new token', function (): void {
    [$user, $site, , $test] = connectionSite();
    [$token, $plain] = connectionToken($user, $test);
    connectionStatus($plain, $test)->assertOk();
    $connections = app(DdevConnections::class);

    expect($connections->canPush($site, $test, $user))->toBeFalse();
    $this->actingAs($user)->get(connectionPage($site, tab: 'import'))->assertSee('data-allow-push', false)->assertDontSee('data-ddev-token', false);
    $this->patch(route('sites.local-access-tokens.update', [$site->slug, $token]), ['abilities' => ['push']])->assertRedirect();

    expect($token->fresh()->abilities)->toBe(['pull', 'push'])->and($connections->canPush($site, $test, $user))->toBeTrue();
    connectionStatus($plain, $test)->assertOk();
    $this->patch(route('sites.local-access-tokens.update', [$site->slug, $token]))->assertRedirect();
    expect($token->fresh()->abilities)->toBe(['pull']);
});

test('replacing a token ends the old one and keeps its name, scope and permissions', function (): void {
    [$user, $site, , $test] = connectionSite();
    [$old, $plain] = connectionToken($user, $test, ['pull', 'push']);

    $this->actingAs($user)->post(route('sites.local-access-tokens.replace', [$site->slug, $old]))->assertRedirect()->assertSessionHas('local_access_token.plain');

    $new = LocalAccessToken::query()->latest('id')->first();
    expect($old->fresh()->revoked_at)->not->toBeNull()
        ->and([$new->name, $new->environment_id, $new->abilities])->toBe(['Laptop', $test->id, ['pull', 'push']])
        ->and($new->connectionState())->toBe(LocalConnectionState::Unverified);
    connectionStatus($plain, $test)->assertUnauthorized();
});

test('a colleague sees a project but can never widen it, replace it or watch it', function (): void {
    [$user, $site, , $test] = connectionSite();
    [$token, $plain] = connectionToken($user, $test);
    $colleague = User::factory()->create(['account_type' => 'agency']);
    $team = Agency::factory()->create(['owner_id' => $user->id]);
    $team->memberships()->create(['user_id' => $colleague->id, 'role' => 'admin', 'joined_at' => now()]);
    $site->update(['agency_id' => $team->id]);

    $this->actingAs($colleague)->get(connectionPage($site))->assertOk()
        ->assertSee($user->name)->assertDontSee('data-connection=', false)
        ->assertDontSee($plain)->assertDontSee($token->token_hash)
        ->assertDontSee('data-ability-form', false)->assertDontSee(route('sites.local-access-tokens.replace', [$site->slug, $token]), false);
    $this->getJson(route('sites.local-access-tokens.show', [$site->slug, $token]))->assertNotFound();
    $this->patch(route('sites.local-access-tokens.update', [$site->slug, $token]), ['abilities' => ['push']])->assertNotFound();
    $this->post(route('sites.local-access-tokens.replace', [$site->slug, $token]))->assertNotFound();
    expect($token->fresh()->abilities)->toBe(['pull'])->and(LocalAccessToken::count())->toBe(1);
});

test('someone who can only look at a site gets no tokens at all', function (): void {
    [$user, $site, , $test] = connectionSite();
    [$token] = connectionToken($user, $test);
    $this->actingAs(User::factory()->create());

    $this->post(route('sites.local-access-tokens.store', $site->slug), ['environment_id' => $test->id])->assertForbidden();
    $this->getJson(route('sites.local-access-tokens.show', [$site->slug, $token]))->assertForbidden();
    $this->patch(route('sites.local-access-tokens.update', [$site->slug, $token]))->assertForbidden();
});

test('a project on one environment says nothing about another', function (): void {
    [$user, $site, , $test] = connectionSite();
    [, $plain] = connectionToken($user, $test, ['pull', 'push'], name: 'Test laptop');
    connectionStatus($plain, $test)->assertOk();

    $this->actingAs($user)->get(connectionPage($site, 'main'))->assertOk()
        ->assertDontSee('Test laptop')->assertDontSee('data-connection=', false)->assertSee('Connect to Production');
    $this->get(connectionPage($site, 'main', 'import'))->assertSee('data-import-step="token" data-state="todo"', false);
});

test('the versions to match are the ones Lifna runs', function (string $image, string $version): void {
    config(['lifna.mariadb.image' => $image]);
    [$user, $site, , $test] = connectionSite();

    $this->actingAs($user)->get(connectionPage($site))->assertOk()
        ->assertSee("MariaDB {$version}")->assertSee("version: '{$version}'")->assertSee("php_version: '{$test->phpVersion()}'");
})->with([['mariadb:11', '11.8'], ['mariadb:10.11', '10.11'], ['registry.example:5000/mariadb:11.4', '11.4']]);

test('the activity log says what a DDEV project did', function (): void {
    [$user, , , $test] = connectionSite();
    [, $plain] = connectionToken($user, $test);
    connectionStatus($plain, $test)->assertOk();

    $entry = Action::where('type', 'audit')->where('metadata->ddev_action', 'status')->sole();
    expect($entry->message)->not->toBe('Done.')->toContain('DDEV')->and($entry->user_id)->toBe($user->id);
});

test('a cleaned copy of Production comes with a warning not to push it back', function (): void {
    [$user, $site, $production, $test] = connectionSite();
    $server = Server::factory()->create(['provider' => 'hetzner', 'status' => 'active']);
    Environment::query()->update(['server_id' => $server->id]);
    foreach ([$production, $test] as $environment) {
        [$token] = connectionToken($user, $environment, ['pull', 'push']);
        app(LocalAccessTokenService::class)->recordVerified($token);
    }

    $this->actingAs($user)->get(connectionPage($site, 'main'))->assertOk()->assertSee('data-push-scrubbed', false);
    $this->get(connectionPage($site, 'main', 'import'))->assertOk()->assertSee('data-push-scrubbed', false);
    $this->get(connectionPage($site, 'develop'))->assertOk()->assertDontSee('data-push-scrubbed', false);
});

test('troubleshooting only suggests what the reader may do', function (): void {
    [, $site, $production] = connectionSite();
    $team = Team::factory()->create();
    $site->update(['team_id' => $team->id]);
    $people = [];
    foreach (TeamRole::cases() as $role) {
        $people[$role->value] = User::factory()->create();
        TeamMembership::create(['team_id' => $team->id, 'user_id' => $people[$role->value]->id, 'role' => $role]);
    }
    $help = fn (string $who): array => app(DdevConnections::class)->troubleshooting($site->fresh(), $production, null, $people[$who]);

    expect($help('owner')['Uploads to Production are off'])->toContain('Choose Allow uploads for an hour')
        ->and($help('developer')['Uploads to Production are off'])->toContain('Ask its owner')
        ->and($help('developer')['The token may not push, start or pause'])->toContain('Turn it on when you create the token')
        ->and($help('viewer')['The token may not push, start or pause'])->toContain('Ask its owner');
});

test('troubleshooting points a connected project at its own controls', function (): void {
    [$user, $site, , $test] = connectionSite();
    [$token] = connectionToken($user, $test);

    $help = app(DdevConnections::class)->troubleshooting($site, $test, $token, $user);

    expect($help['The token is invalid, expired or revoked'])->toContain('Choose Replace beside your project')
        ->and($help['The token may not push, start or pause'])->toContain('Choose Permissions beside your project')
        ->and($help)->not->toHaveKey('Uploads to Production are off');
});

test('a returning developer sees their project before setup, on both tabs, and who may change it', function (): void {
    [$user, $site, , $test] = connectionSite();
    [, $plain] = connectionToken($user, $test, ['pull', 'push'], name: 'Studio laptop');
    connectionStatus($plain, $test)->assertOk();
    $this->actingAs($user);

    $this->get(connectionPage($site))->assertOk()
        ->assertSeeInOrder(['data-connection="verified"', 'data-ddev-setup'], false)
        ->assertSeeInOrder(['data-access-rules', 'Anyone who can change this site', 'revoke'], false);
    $this->get(connectionPage($site, 'develop', 'import'))->assertOk()
        ->assertSee('data-import-step="token" data-state="done"', false);
});

test('the DDEV tab keeps its safe defaults, its guidance and its honest status', function (): void {
    [$user, $site, , $test] = connectionSite();
    $this->actingAs($user);

    $page = $this->get(connectionPage($site))->assertOk()
        ->assertSeeInOrder(['New to DDEV?', 'Match Test’s versions', 'Troubleshooting'])
        ->assertSee('data-ddev-beginner', false)->assertSee('data-ddev-runtime', false)->assertSee('data-ddev-troubleshooting', false)
        ->assertSee('php_version')->getContent();
    preg_match_all('/<input[^>]*name="abilities\[\]"[^>]*>/', (string) $page, $abilities);
    expect($abilities[0])->toHaveCount(2)
        ->and(implode('', $abilities[0]))->not->toContain('checked');
    foreach ([7, 30, 90] as $days) {
        expect($page)->toContain("<option value=\"{$days}\"");
    }

    connectionToken($user, $test);
    $this->get(connectionPage($site))->assertSee('Waiting for your project')->assertSee('never used')->assertSee('Expires');
});

test('Production import names where the data goes and how long it is open', function (): void {
    [$user, $site, $production] = connectionSite();
    connectionToken($user, $production, ['pull', 'push']);
    $this->actingAs($user);

    $this->get(connectionPage($site, 'main', 'import'))->assertOk()
        ->assertSeeInOrder(['Allow uploads for an hour', 'data-push-target="main"', 'Acme, Production', 'LIFNA_CONFIRM_PUSH=acme/main'], false);

    $production->update(['data_uploads_allowed_until' => now()->addHour()]);
    $this->get(connectionPage($site, 'main', 'import'))->assertOk()
        ->assertSee('data-import-step="allow" data-state="done"', false)->assertDontSee('Allow uploads for an hour');
});
