<?php

use App\Enums\TeamRole;
use App\Models\Action;
use App\Models\Environment;
use App\Models\McpClient;
use App\Models\McpGrant;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\Team;
use App\Models\User;
use App\Notifications\EmailChangeLinkNotification;
use App\Notifications\EmailChangeRequestedNotification;
use App\Services\EnvironmentService;
use App\Services\LocalAccessTokenService;
use App\Services\LogRedactor;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;

/** @return array{User, User, Site, Environment} */
function teamSiteWithViewer(): array
{
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $team = Team::create(['name' => 'Acme', 'slug' => 'acme-team']);
    $team->members()->attach($owner->id, ['role' => TeamRole::Owner]);
    $team->members()->attach($viewer->id, ['role' => TeamRole::Viewer]);
    $site = Site::factory()->create(['user_id' => $owner->id, 'team_id' => $team->id, 'slug' => 'acme', 'db_driver' => 'mariadb']);
    $env = Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main', 'status' => 'active']);

    return [$owner, $viewer, $site, $env];
}

function accountToken(User $user, array $abilities = LocalAccessTokenService::CLI_ABILITIES): string
{
    return app(LocalAccessTokenService::class)->issue($user, null, null, 'Test token', $abilities, now()->addDay())[1];
}

test('a read-only team member cannot copy a site with a token', function (): void {
    [$owner, $viewer, $site, $env] = teamSiteWithViewer();

    foreach (['api.ddev.environments.pull-database', 'api.ddev.environments.pull-files'] as $route) {
        $this->withToken(accountToken($viewer))->get(route($route, [$site->slug, $env->slug]))->assertForbidden();
    }
    $this->withToken(accountToken($owner))->get(route('api.ddev.environments.status', [$site->slug, $env->slug]))->assertOk();
});

test('a blocked account cannot use its tokens', function (): void {
    [$owner, , $site, $env] = teamSiteWithViewer();
    $token = accountToken($owner);
    $owner->update(['blocked_at' => now()]);

    $this->withToken($token)->get(route('api.ddev.environments.status', [$site->slug, $env->slug]))->assertForbidden();
});

test('the command line lists team sites and drops them when someone leaves the team', function (): void {
    [$owner, $viewer, $site] = teamSiteWithViewer();

    $this->withToken(accountToken($viewer))->getJson(route('api.cli.sites.index'))->assertOk()->assertJsonPath('sites.0.slug', $site->slug);

    $site->team->members()->detach($owner->id);
    auth()->forgetGuards();
    $this->withToken(accountToken($owner))->getJson(route('api.cli.sites.index'))->assertOk()->assertJsonCount(0, 'sites');
});

test('the SQL console keeps no copy of the rows it shows', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $output = $this->actingAs($owner)
        ->postJson(route('environments.db-console.run', [$site->slug, $env->slug]), ['sql' => "SELECT mail FROM users_field_data WHERE name = 'jo'"])
        ->assertOk()->json('output');

    $action = Action::where('type', 'db_query')->sole();
    expect($output)->not->toBe('')
        ->and($action->log)->toContain('SELECT mail')->toContain('not stored')->not->toContain($output)
        ->and($action->message)->not->toContain('jo');
});

test('only people who can change a site read its console logs', function (string $type): void {
    [$owner, $viewer, $site, $env] = teamSiteWithViewer();
    $action = Action::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => $type, 'status' => 'success', 'message' => 'typed-secret', 'log' => 'printed-secret']);

    foreach (['actions.show', 'actions.json'] as $route) {
        $this->actingAs($viewer)->get(route($route, [$site->slug, $action->id]))->assertOk()->assertDontSee('printed-secret')->assertDontSee('typed-secret');
        $this->actingAs($owner)->get(route($route, [$site->slug, $action->id]))->assertOk()->assertSee('printed-secret');
    }
    expect($action->fresh()->log)->toBe('printed-secret');
})->with(['db_query', 'shell']);

test('a new email address needs the password and only counts once its link is opened', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'jo@acme.example', 'password' => Hash::make('Current-password1!')]);

    $this->actingAs($user)->patch(route('account.profile.update'), ['name' => 'Jo', 'email' => 'new@acme.example'])->assertSessionHasErrors('current_password');
    $this->patch(route('account.profile.update'), ['name' => 'Jo', 'email' => 'new@acme.example', 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
    Notification::assertNothingSent();

    $this->patch(route('account.profile.update'), ['name' => 'Jo', 'email' => 'new@acme.example', 'current_password' => 'Current-password1!'])->assertSessionHasNoErrors();
    expect($user->fresh()->email)->toBe('jo@acme.example');
    Notification::assertSentTo($user, EmailChangeRequestedNotification::class);

    $url = '';
    Notification::assertSentOnDemand(EmailChangeLinkNotification::class, function (EmailChangeLinkNotification $notification, array $channels, object $notifiable) use (&$url): bool {
        $url = $notification->url;

        return $notifiable->routes['mail'] === 'new@acme.example';
    });

    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $this->actingAs($user)->get(str_replace('new%40', 'other%40', $url))->assertForbidden();
    $this->actingAs($user)->get($url)->assertRedirect(route('account.show'))->assertSessionHas('success');
    expect($user->fresh()->email)->toBe('new@acme.example');

    $this->actingAs($user->fresh())->get($url)->assertSessionHas('error');
});

test('an email link stops working when someone else takes the address', function (): void {
    Notification::fake();
    $user = User::factory()->create(['password' => Hash::make('Current-password1!')]);
    $this->actingAs($user)->patch(route('account.profile.update'), ['name' => 'Jo', 'email' => 'new@acme.example', 'current_password' => 'Current-password1!']);
    $url = '';
    Notification::assertSentOnDemand(EmailChangeLinkNotification::class, function (EmailChangeLinkNotification $notification) use (&$url): bool {
        $url = $notification->url;

        return true;
    });
    User::factory()->create(['email' => 'new@acme.example']);

    $this->get($url)->assertSessionHas('error');
    expect($user->fresh()->email)->not->toBe('new@acme.example');
});

test('GitHub is only connected after the two-factor step', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    $user = User::factory()->create(['email' => 'mona@acme.example', 'github_id' => null]);
    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_login_token']),
        'https://api.github.com/user' => Http::response(['id' => 12345, 'login' => 'octocat', 'email' => null]),
        'https://api.github.com/user/emails' => Http::response([['email' => 'mona@acme.example', 'primary' => true, 'verified' => true]]),
    ]);

    $this->withSession(['github_oauth_state' => 'known-state'])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('two-factor.challenge'));
    expect($user->fresh()->github_id)->toBeNull()->and($user->fresh()->getGithubTokenDecrypted())->toBeNull()
        ->and(json_encode(session()->all()))->not->toContain('gho_login_token');

    $code = app(PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp($user->getTwoFactorSecretDecrypted());
    $this->post(route('two-factor.challenge.store'), ['code' => $code]);
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->github_id)->toBe('12345')->and($user->fresh()->getGithubTokenDecrypted())->toBe('gho_login_token');
});

test('two-factor guesses are limited per account, whatever address they come from', function (): void {
    $user = User::factory()->create(['password' => Hash::make('Current-password1!')]);
    $statuses = [];
    foreach (range(1, 11) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$attempt}"]);
        $this->post(route('login.post'), ['email' => $user->email, 'password' => 'Current-password1!']);
        $statuses[] = $this->post(route('two-factor.challenge.store'), ['code' => '000000'])->getStatusCode();
    }

    expect($statuses[9])->toBe(302)->and($statuses[10])->toBe(429);
});

test('changing the password signs out other browsers but not this one', function (): void {
    $user = User::factory()->create(['password' => Hash::make('Current-password1!')]);
    auth()->login($user);
    $this->get(route('account.show'))->assertOk();
    $this->patch(route('account.password.update'), ['current_password' => 'Current-password1!', 'password' => 'New-secure-password1!', 'password_confirmation' => 'New-secure-password1!'])->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->get(route('account.show'))->assertOk();

    User::whereKey($user->id)->update(['password' => Hash::make('Changed-elsewhere1!')]);
    auth()->forgetGuards();
    $this->get(route('account.show'))->assertRedirect(route('login'));
});

test('resetting a forgotten password ends command line and AI assistant access', function (): void {
    $user = User::factory()->create();
    accountToken($user);
    $client = McpClient::query()->forceCreate(['client_id' => 'client', 'name' => 'Assistant', 'redirect_uris' => ['https://assistant.example/callback']]);
    $grant = McpGrant::create(['user_id' => $user->id, 'mcp_client_id' => $client->id, 'scopes' => [McpGrant::SCOPE_READ], 'allow_production' => false, 'access_token_hash' => 'hash', 'refresh_token_hash' => 'refresh', 'refresh_expires_at' => now()->addDay()]);

    $this->post(route('password.store'), [
        'token' => Password::createToken($user), 'email' => $user->email, 'password' => 'New-secure-password1!', 'password_confirmation' => 'New-secure-password1!',
    ])->assertRedirect(route('login'));

    expect($user->localAccessTokens()->whereNull('revoked_at')->exists())->toBeFalse()
        ->and($grant->fresh()->revoked_at)->not->toBeNull();
});

test('a domain that belongs to Lifna or is already in use is refused', function (): void {
    config()->set('lifna.pod.domain', 'tenants.example');
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'feature-x']);
    $other = Site::factory()->create(['custom_domain' => 'taken-site.example']);
    SiteDomain::create(['site_id' => $other->id, 'domain' => 'taken-domain.example', 'is_primary' => false]);
    Environment::factory()->create(['site_id' => $other->id, 'custom_domain' => 'taken-env.example']);

    foreach (['lifna.io', 'cloud.lifna.io', 'other.tenants.example', 'taken-site.example', 'Taken-Domain.example', 'taken-env.example'] as $domain) {
        $this->actingAs($owner)->post(route('environments.domain', [$site->slug, $env->slug]), ['custom_domain' => $domain])->assertSessionHasErrors('custom_domain');
        $this->actingAs($owner)->post(route('sites.domain', $site->slug), ['custom_domain' => $domain])->assertSessionHasErrors('custom_domain');
    }
    expect($env->fresh()->custom_domain)->toBeNull();

    $this->actingAs($owner)->post(route('environments.domain', [$site->slug, $env->slug]), ['custom_domain' => 'free.example'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('environments.domain', [$site->slug, $env->slug]), ['custom_domain' => 'free.example'])->assertSessionHasNoErrors();
});

test('a site cannot take an address that looks like Lifna itself', function (): void {
    $this->actingAs(User::factory()->create())
        ->post(route('sites.store'), ['name' => 'Login', 'slug' => 'login', 'type' => 'new'])
        ->assertSessionHasErrors('slug');
});

test('an environment cannot share a container name with another site', function (): void {
    Queue::fake();
    $acme = Site::factory()->create(['slug' => 'acme']);
    $shop = Site::factory()->create(['slug' => 'acme-shop']);
    Environment::factory()->create(['site_id' => $shop->id, 'slug' => 'main', 'type' => 'production']);
    $service = app(EnvironmentService::class);

    expect(fn () => $service->createPreviewEnvironment($shop, 'feature'))->not->toThrow(RuntimeException::class);
    Environment::factory()->create(['site_id' => $acme->id, 'slug' => 'shop-develop']);
    expect(fn () => $service->createDevelopEnvironment($shop))->toThrow(RuntimeException::class, 'already taken');
});

test('billing events are refused in production until webhook signing is set up', function (): void {
    config()->set('cashier.webhook.secret');
    app()->detectEnvironment(fn (): string => 'production');

    $this->postJson('/stripe/webhook', ['type' => 'invoice.payment_succeeded', 'data' => ['object' => ['customer' => 'cus_x']]])->assertForbidden();
});

test('a forwarded path prefix never reaches links', function (): void {
    $this->get(route('login'), ['X-Forwarded-Prefix' => '/injected'])->assertOk()->assertDontSee('/injected');
});

test('more kinds of secret are redacted from logs', function (string $secret): void {
    expect((new LogRedactor)->redact("before {$secret} after"))->not->toContain('Zx9')->toContain('before')->toContain('after')
        ->and(LogRedactor::forWebServerLogs()->redact("before {$secret} after"))->not->toContain('Zx9');
})->with(['whsec_Zx9aaaaaaaaaaaaaaaaaaaaa', 'rk_live_Zx9aaaaaaaaaaaaaaaaa', 'github_pat_Zx9aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'mysql://drupal:Zx9secret@db/drupal']);
