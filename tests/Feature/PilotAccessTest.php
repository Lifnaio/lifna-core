<?php

use App\Models\Environment;
use App\Models\McpGrant;
use App\Models\McpToolCall;
use App\Models\Site;
use App\Models\User;
use App\Notifications\AiConnectionExpiringNotification;
use App\Services\Mcp\McpOAuthService;
use Illuminate\Support\Facades\Notification;

const PILOT_ACCESS_REDIRECT = 'https://pilot.example/integrations/lifna-core/callback';

beforeEach(function (): void {
    $this->user = User::factory()->create(['account_type' => 'customer']);
    $this->site = Site::factory()->for($this->user)->create(['slug' => 'acme', 'name' => 'Acme']);
    Environment::factory()->for($this->site)->create(['slug' => 'main', 'name' => 'Production', 'type' => 'production', 'branch' => 'main']);
    $this->client = app(McpOAuthService::class)->registerClient('Lifna Pilot', [PILOT_ACCESS_REDIRECT]);
});

function pilotAccessGrant(object $test, array $scopes = [McpGrant::SCOPE_READ]): array
{
    $oauth = app(McpOAuthService::class);
    $verifier = str_repeat('v', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $code = $oauth->issueCode($test->user, $test->client, PILOT_ACCESS_REDIRECT, $challenge, $scopes, null, false);
    $tokens = $oauth->exchangeCode($code, $test->client->client_id, PILOT_ACCESS_REDIRECT, $verifier);

    return [McpGrant::latest('id')->firstOrFail(), $tokens];
}

test('a connection ends a year after it is approved however often it refreshes', function (): void {
    [$grant, $tokens] = pilotAccessGrant($this);

    expect($grant->expires_at->toDateString())->toBe(now()->addDays(365)->toDateString());

    $ends = $grant->expires_at->copy();
    $refreshed = $tokens;
    foreach (range(1, 14) as $month) {
        $this->travelTo(now()->addDays(25));
        $refreshed = app(McpOAuthService::class)->refresh($refreshed['refresh_token'], $this->client->client_id);
        expect($refreshed)->not->toBeNull();
    }

    expect($grant->refresh()->expires_at->equalTo($ends))->toBeTrue()
        ->and($grant->refresh_expires_at->equalTo($ends))->toBeTrue()
        ->and($refreshed['expires_in'])->toBe(3600);

    $this->travelTo($ends->copy()->addMinute());
    expect(app(McpOAuthService::class)->refresh($refreshed['refresh_token'], $this->client->client_id))->toBeNull();
    $this->withToken($refreshed['access_token'])->getJson(route('api.pilot.sites.index'))->assertStatus(401);
    expect(McpGrant::active()->count())->toBe(0);
});

test('a connection can never be set to last longer than a year', function (): void {
    putenv('LIFNA_MCP_GRANT_LIFETIME_DAYS=900');
    $config = require base_path('config/lifna.php');
    putenv('LIFNA_MCP_GRANT_LIFETIME_DAYS');

    expect($config['mcp']['grant_lifetime_days'])->toBe(365);
});

test('the access token stops at the end of the connection', function (): void {
    [$grant, $tokens] = pilotAccessGrant($this);
    $grant->forceFill(['expires_at' => now()->addMinutes(10)])->save();
    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.sites.index'))->assertOk();

    $this->travelTo(now()->addMinutes(11));
    $grant->forceFill(['access_expires_at' => now()->addMinutes(30)])->save();

    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.sites.index'))->assertStatus(401);
});

test('customers get an email 30 and 7 days before a connection ends and when it has', function (): void {
    Notification::fake();
    [$grant] = pilotAccessGrant($this);

    $this->travelTo($grant->expires_at->copy()->subDays(40));
    $this->artisan('lifna:notify-expiring-ai-connections')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travelTo($grant->expires_at->copy()->subDays(30));
    $this->artisan('lifna:notify-expiring-ai-connections')->assertSuccessful();
    $this->artisan('lifna:notify-expiring-ai-connections')->assertSuccessful();
    Notification::assertSentToTimes($this->user, AiConnectionExpiringNotification::class, 1);

    $this->travelTo($grant->expires_at->copy()->subDays(7));
    $this->artisan('lifna:notify-expiring-ai-connections')->assertSuccessful();
    Notification::assertSentTo($this->user, AiConnectionExpiringNotification::class, fn ($n): bool => $n->daysLeft === 7);

    $this->travelTo($grant->expires_at->copy()->addHour());
    $this->artisan('lifna:notify-expiring-ai-connections')->assertSuccessful();
    $this->artisan('lifna:notify-expiring-ai-connections')->assertSuccessful();
    Notification::assertSentToTimes($this->user, AiConnectionExpiringNotification::class, 3);
    Notification::assertSentTo($this->user, AiConnectionExpiringNotification::class, fn ($n): bool => $n->daysLeft === 0
        && str_contains((string) $n->toMail($this->user)->subject, 'no longer connected'));
});

test('a disconnected connection gets no expiry emails', function (): void {
    Notification::fake();
    [$grant] = pilotAccessGrant($this);
    app(McpOAuthService::class)->revoke($grant);

    $this->travelTo($grant->expires_at->copy()->subDays(5));
    $this->artisan('lifna:notify-expiring-ai-connections')->assertSuccessful();

    Notification::assertNothingSent();
});

test('every Pilot read is logged against the connection, refused ones included', function (): void {
    [$grant, $tokens] = pilotAccessGrant($this);

    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.sites.index'))->assertOk();
    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.environments.show', ['acme', 'main']))->assertOk();
    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.deployments.index', ['acme', 'limit' => 5]))->assertOk();
    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.sites.show', 'not-mine'))->assertNotFound();
    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.previews.index', 'acme'))->assertOk();

    $calls = McpToolCall::where('mcp_grant_id', $grant->id)->orderBy('id')->get();

    expect($calls->pluck('tool')->all())->toBe([
        'pilot_api.sites.index',
        'pilot_api.environments.show',
        'pilot_api.deployments.index',
        'pilot_api.sites.show',
        'pilot_api.previews.index',
    ])
        ->and($calls->pluck('outcome')->all())->toBe(['ok', 'ok', 'ok', 'denied', 'ok'])
        ->and($calls[1]->site_id)->toBe($this->site->id)
        ->and($calls[1]->environment_id)->toBe($this->site->environments()->where('slug', 'main')->value('id'))
        ->and($calls[2]->arguments)->toMatchArray(['site' => 'acme', 'limit' => '5'])
        ->and($calls->every(fn (McpToolCall $c): bool => $c->user_id === $this->user->id))->toBeTrue();
});

test('customers can see what a connection looked at, and only their own', function (): void {
    [$grant, $tokens] = pilotAccessGrant($this);
    $this->withToken($tokens['access_token'])->getJson(route('api.pilot.environments.show', ['acme', 'main']))->assertOk();

    $this->actingAs($this->user)->get(route('account.show', ['tab' => 'connected']))
        ->assertOk()
        ->assertSee(route('account.mcp-grants.show', $grant))
        ->assertSee('ends ' . $grant->expires_at->toFormattedDateString());

    $this->actingAs($this->user)->get(route('account.mcp-grants.show', $grant))
        ->assertOk()
        ->assertSee('Lifna Pilot')
        ->assertSee('pilot_api.environments.show')
        ->assertSee('Acme')
        ->assertSee('Ends ' . $grant->expires_at->toFormattedDateString());

    $this->actingAs(User::factory()->create(['account_type' => 'customer']))
        ->get(route('account.mcp-grants.show', $grant))
        ->assertNotFound();
});
