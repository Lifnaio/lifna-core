<?php

use App\Jobs\DeployEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\McpClient;
use App\Models\McpGrant;
use App\Models\McpToolCall;
use App\Models\Site;
use App\Models\User;
use App\Services\Mcp\McpOAuthService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

const MCP_REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

beforeEach(function (): void {
    $this->user = User::factory()->create(['account_type' => 'customer']);
    $this->site = Site::factory()->for($this->user)->create(['slug' => 'acme', 'name' => 'Acme']);
    $this->prod = Environment::factory()->for($this->site)->create([
        'slug' => 'main', 'name' => 'Production', 'type' => 'production', 'deploy_mode' => 'manual', 'status' => 'active',
    ]);
    $this->dev = Environment::factory()->for($this->site)->create([
        'slug' => 'develop', 'name' => 'Develop', 'type' => 'development', 'deploy_mode' => 'auto', 'branch' => 'develop', 'status' => 'active',
    ]);
    $this->client = app(McpOAuthService::class)->registerClient('Claude', [MCP_REDIRECT]);
});

function pkcePair(): array
{
    $verifier = Str::random(64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    return [$verifier, $challenge];
}

/**
 * @return array{0: string, 1: McpGrant} access token and grant
 */
function mcpAccess(User $user, McpClient $client, array $scopes = [McpGrant::SCOPE_READ], ?array $siteIds = null, bool $production = false): array
{
    $oauth = app(McpOAuthService::class);
    [$verifier, $challenge] = pkcePair();
    $code = $oauth->issueCode($user, $client, MCP_REDIRECT, $challenge, $scopes, $siteIds, $production);
    $tokens = $oauth->exchangeCode($code, $client->client_id, MCP_REDIRECT, $verifier);

    return [$tokens['access_token'], McpGrant::latest('id')->first()];
}

function mcpCall($test, string $token, string $tool, array $arguments = []): array
{
    return $test->withToken($token)
        ->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]])
        ->assertOk()
        ->json('result');
}

test('discovery metadata points clients at the OAuth endpoints', function (): void {
    $this->getJson('/.well-known/oauth-protected-resource')
        ->assertOk()
        ->assertJson(['resource' => route('api.mcp'), 'authorization_servers' => [url('/')]]);

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJson([
            'authorization_endpoint' => route('mcp.oauth.authorize'),
            'token_endpoint' => route('mcp.oauth.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'code_challenge_methods_supported' => ['S256'],
        ]);
});

test('the MCP endpoint asks unauthenticated clients to sign in', function (): void {
    $this->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="' . route('mcp.oauth.protected-resource') . '"');
});

test('client registration only accepts safe redirect URIs', function (string $uri, bool $ok): void {
    $response = $this->postJson(route('mcp.oauth.register'), ['client_name' => 'Tool', 'redirect_uris' => [$uri]]);

    $ok ? $response->assertCreated()->assertJsonStructure(['client_id']) : $response->assertStatus(400);
})->with([
    'https' => ['https://claude.ai/api/mcp/auth_callback', true],
    'loopback http' => ['http://localhost:33418/callback', true],
    'desktop scheme' => ['cursor://anysphere.cursor-retrieval/oauth/callback', true],
    'remote http' => ['http://evil.example/callback', false],
    'javascript' => ['javascript:alert(1)', false],
    'data' => ['data:text/html,hi', false],
]);

test('full OAuth flow issues a token that can initialize and list tools', function (): void {
    [$verifier, $challenge] = pkcePair();
    $params = [
        'response_type' => 'code',
        'client_id' => $this->client->client_id,
        'redirect_uri' => MCP_REDIRECT,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'state' => 'xyz',
        'scope' => 'mcp:read mcp:write',
    ];

    $this->actingAs($this->user)
        ->get(route('mcp.oauth.authorize', $params))
        ->assertOk()
        ->assertSee('Allow Claude to access Lifna?')
        ->assertSee('claude.ai');

    // Browsers apply form-action to the post-submit redirect, so the callback origin must be allowed.
    expect($this->actingAs($this->user)->get(route('mcp.oauth.authorize', $params))->headers->get('Content-Security-Policy'))
        ->toEndWith("form-action 'self' https://claude.ai");
    expect($this->actingAs($this->user)->get(route('account.show'))->headers->get('Content-Security-Policy'))
        ->toContain("form-action 'self'")->not->toContain('claude.ai');

    $redirect = $this->actingAs($this->user)
        ->post(route('mcp.oauth.authorize.decide'), $params + ['decision' => 'approve', 'scopes' => ['mcp:read', 'mcp:write'], 'site_mode' => 'all'])
        ->assertRedirect()
        ->headers->get('Location');

    expect($redirect)->toStartWith(MCP_REDIRECT . '?');
    parse_str((string) parse_url((string) $redirect, PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('xyz');

    $tokens = $this->postJson(route('mcp.oauth.token'), [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => $this->client->client_id,
        'redirect_uri' => MCP_REDIRECT,
        'code_verifier' => $verifier,
    ])->assertOk()->json();

    expect($tokens['token_type'])->toBe('Bearer')
        ->and($tokens['scope'])->toBe('mcp:read mcp:write');

    $grant = McpGrant::sole();
    expect($grant->access_token_hash)->not->toBe($tokens['access_token'])
        ->and($grant->allow_production)->toBeFalse()
        ->and($grant->site_ids)->toBeNull();

    $this->withToken($tokens['access_token'])
        ->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']])
        ->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-06-18')
        ->assertJsonPath('result.serverInfo.name', 'lifna');

    $tools = collect($this->withToken($tokens['access_token'])
        ->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])
        ->assertOk()
        ->json('result.tools'))->pluck('name');

    expect($tools)->toContain('list_sites', 'deploy', 'create_backup')
        ->and($tools)->not->toContain('drush');

    // The code is single-use.
    $this->postJson(route('mcp.oauth.token'), [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'client_id' => $this->client->client_id,
        'redirect_uri' => MCP_REDIRECT,
        'code_verifier' => $verifier,
    ])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
});

test('a wrong PKCE verifier is rejected and burns the code', function (): void {
    $oauth = app(McpOAuthService::class);
    [$verifier, $challenge] = pkcePair();
    $code = $oauth->issueCode($this->user, $this->client, MCP_REDIRECT, $challenge, [McpGrant::SCOPE_READ], null, false);

    expect($oauth->exchangeCode($code, $this->client->client_id, MCP_REDIRECT, Str::random(64)))->toBeNull()
        ->and($oauth->exchangeCode($code, $this->client->client_id, MCP_REDIRECT, $verifier))->toBeNull()
        ->and(McpGrant::count())->toBe(0);
});

test('the consent page never redirects to an unregistered URI', function (): void {
    [, $challenge] = pkcePair();

    $this->actingAs($this->user)
        ->get(route('mcp.oauth.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->client_id,
            'redirect_uri' => 'https://evil.example/steal',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]))
        ->assertOk()
        ->assertSee('does not match')
        ->assertDontSee('Allow Claude');

    $this->actingAs($this->user)
        ->post(route('mcp.oauth.authorize.decide'), [
            'client_id' => $this->client->client_id,
            'redirect_uri' => 'https://evil.example/steal',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'decision' => 'approve',
        ])
        ->assertOk()
        ->assertSee('does not match');

    expect(McpGrant::count())->toBe(0);
});

test('refresh tokens rotate and a replayed one revokes the connection', function (): void {
    $oauth = app(McpOAuthService::class);
    [$verifier, $challenge] = pkcePair();
    $code = $oauth->issueCode($this->user, $this->client, MCP_REDIRECT, $challenge, [McpGrant::SCOPE_READ], null, false);
    $first = $oauth->exchangeCode($code, $this->client->client_id, MCP_REDIRECT, $verifier);

    $second = $this->postJson(route('mcp.oauth.token'), [
        'grant_type' => 'refresh_token',
        'refresh_token' => $first['refresh_token'],
        'client_id' => $this->client->client_id,
    ])->assertOk()->json();

    expect($second['refresh_token'])->not->toBe($first['refresh_token']);

    $this->withToken($first['access_token'])->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401);
    $this->withToken($second['access_token'])->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertOk();

    // Someone replays the old refresh token: the whole connection is cut.
    $this->postJson(route('mcp.oauth.token'), [
        'grant_type' => 'refresh_token',
        'refresh_token' => $first['refresh_token'],
        'client_id' => $this->client->client_id,
    ])->assertStatus(400);

    expect(McpGrant::sole()->revoked_at)->not->toBeNull();
    $this->withToken($second['access_token'])->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401);
});

test('read-only connections cannot see or call write tools', function (): void {
    [$token] = mcpAccess($this->user, $this->client);

    $tools = collect($this->withToken($token)
        ->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->json('result.tools'));

    expect($tools->pluck('name'))->not->toContain('deploy', 'drush', 'clear_cache')
        ->and($tools->every(fn (array $t): bool => $t['annotations']['readOnlyHint'] === true))->toBeTrue();

    $result = mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'develop']);
    expect($result['isError'])->toBeTrue()
        ->and(McpToolCall::sole()->outcome)->toBe('denied');
});

test('connections only reach sites they were granted, never other tenants, even for admins', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->user->assignRole('admin');
    $other = Site::factory()->create(['slug' => 'someone-else']);
    $second = Site::factory()->for($this->user)->create(['slug' => 'second']);

    [$allToken] = mcpAccess($this->user, $this->client);
    $sites = collect(mcpCall($this, $allToken, 'list_sites')['structuredContent']['sites'])->pluck('slug');
    expect($sites->all())->toBe(['acme', 'second']);

    expect(mcpCall($this, $allToken, 'get_site', ['site' => 'someone-else'])['isError'])->toBeTrue();

    [$oneToken] = mcpAccess($this->user, $this->client, siteIds: [$second->id]);
    expect(collect(mcpCall($this, $oneToken, 'list_sites')['structuredContent']['sites'])->pluck('slug')->all())->toBe(['second'])
        ->and(mcpCall($this, $oneToken, 'get_site', ['site' => 'acme'])['isError'])->toBeTrue()
        ->and($other->exists)->toBeTrue();
});

test('environment details never include env var values', function (): void {
    $this->prod->env_vars = ['STRIPE_SECRET_KEY' => 'sk_live_supersecret'];
    $this->prod->pending_env_vars = ['STRIPE_SECRET_KEY' => 'sk_live_newsecret'];
    $this->prod->save();
    [$token] = mcpAccess($this->user, $this->client);

    $result = mcpCall($this, $token, 'get_environment', ['site' => 'acme', 'environment' => 'main']);

    expect(json_encode($result))->not->toContain('sk_live')
        ->and($result['structuredContent']['environment']['pending_env_var_changes']['changed'])->toBe(['STRIPE_SECRET_KEY']);
});

test('production changes are refused unless the connection opted in', function (): void {
    Queue::fake();
    [$token] = mcpAccess($this->user, $this->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_WRITE]);

    $result = mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'main']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('not allowed to change production');
    Queue::assertNothingPushed();
});

test('non-production deploys run straight away and are recorded as the user via the AI client', function (): void {
    Queue::fake();
    [$token] = mcpAccess($this->user, $this->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_WRITE]);

    $result = mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'develop']);

    expect($result['isError'])->toBeFalse();
    Queue::assertPushed(DeployEnvironmentJob::class);
    $action = Action::where('type', 'deploy')->sole();
    expect($action->user_id)->toBe($this->user->id)
        ->and($action->message)->toBe('Deployment accepted and queued.')
        ->and($action->metadata['trigger'])->toBe('mcp')
        ->and(Action::where('type', 'deploy')->value('log'))->toContain('via Claude');
});

test('production deploys need a single-use confirm token', function (): void {
    Queue::fake();
    [$token] = mcpAccess($this->user, $this->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_WRITE], production: true);

    $first = mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'main']);
    expect($first['isError'])->toBeFalse()
        ->and($first['content'][0]['text'])->toContain('Confirmation needed');
    Queue::assertNothingPushed();

    preg_match('/lmcc_[A-Za-z0-9]+/', (string) $first['content'][0]['text'], $m);
    $confirm = $m[0];

    // A token for one request can't approve a different one, and a misuse burns it.
    expect(mcpCall($this, $token, 'clear_cache', ['site' => 'acme', 'environment' => 'main', 'confirm_token' => $confirm])['isError'])->toBeTrue()
        ->and(mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'main', 'confirm_token' => $confirm])['isError'])->toBeTrue();
    Queue::assertNothingPushed();

    $first = mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'main']);
    preg_match('/lmcc_[A-Za-z0-9]+/', (string) $first['content'][0]['text'], $m);

    $approved = mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'main', 'confirm_token' => $m[0]]);
    expect($approved['isError'])->toBeFalse()
        ->and($approved['structuredContent']['queued'])->toBeTrue();
    Queue::assertPushed(DeployEnvironmentJob::class, 1);

    $replay = mcpCall($this, $token, 'deploy', ['site' => 'acme', 'environment' => 'main', 'confirm_token' => $m[0]]);
    expect($replay['isError'])->toBeTrue();

    $logged = McpToolCall::where('tool', 'deploy')->pluck('arguments')->map(fn ($a) => $a['confirm_token'] ?? null)->filter()->unique()->values()->all();
    expect($logged)->toBe(['[supplied]']);
});

test('drush only runs allowlisted commands with safe arguments', function (): void {
    [$token] = mcpAccess($this->user, $this->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_EXEC]);

    $ok = mcpCall($this, $token, 'drush', ['site' => 'acme', 'environment' => 'develop', 'command' => 'pm:list', 'args' => ['--status=enabled']]);
    expect($ok['isError'])->toBeFalse()
        ->and($ok['content'][0]['text'])->toContain("pm:list '--status=enabled'")
        ->and(Action::where('type', 'drush')->sole()->message)->toBe('drush pm:list finished.');

    expect(mcpCall($this, $token, 'drush', ['site' => 'acme', 'environment' => 'develop', 'command' => 'sql:drop'])['isError'])->toBeTrue()
        ->and(mcpCall($this, $token, 'drush', ['site' => 'acme', 'environment' => 'develop', 'command' => 'status', 'args' => ['; rm -rf /']])['isError'])->toBeTrue()
        ->and(mcpCall($this, $token, 'drush', ['site' => 'acme', 'environment' => 'develop', 'command' => 'status', 'args' => ['$(id)']])['isError'])->toBeTrue();

    // Changing commands also need deploy access.
    $cron = mcpCall($this, $token, 'drush', ['site' => 'acme', 'environment' => 'develop', 'command' => 'cron']);
    expect($cron['isError'])->toBeTrue()
        ->and($cron['content'][0]['text'])->toContain('mcp:write');
});

test('drush refuses options that are not on the command allowlist', function (): void {
    [$token] = mcpAccess($this->user, $this->client, [McpGrant::SCOPE_READ, McpGrant::SCOPE_EXEC]);
    $call = fn (string $command, array $args): array => mcpCall($this, $token, 'drush', ['site' => 'acme', 'environment' => 'develop', 'command' => $command, 'args' => $args]);

    foreach (['--include=/var/www/html/web/sites/default/files/x', '--config=web/sites/default/files', '--root=/tmp', '--alias-path=tmp', '-r', '--debug'] as $arg) {
        $result = $call('status', [$arg]);
        expect($result['isError'])->toBeTrue()
            ->and($result['content'][0]['text'])->toContain('does not accept');
    }

    expect($call('watchdog:show', ['--count=20', '--severity=Error'])['isError'])->toBeFalse()
        ->and($call('status', ['--format=json'])['isError'])->toBeFalse()
        ->and(Action::where('type', 'drush')->count())->toBe(2);
});

test('tool calls are rate limited per connection', function (): void {
    config()->set('lifna.mcp.reads_per_minute', 2);
    [$token] = mcpAccess($this->user, $this->client);

    mcpCall($this, $token, 'list_sites');
    mcpCall($this, $token, 'list_sites');
    $third = mcpCall($this, $token, 'list_sites');

    expect($third['isError'])->toBeTrue()
        ->and($third['content'][0]['text'])->toContain('Rate limit')
        ->and(McpToolCall::where('outcome', 'rate_limited')->count())->toBe(1);
});

test('account page lists AI connections and disconnecting cuts access', function (): void {
    [$token, $grant] = mcpAccess($this->user, $this->client);
    mcpCall($this, $token, 'list_sites');

    $this->actingAs($this->user)->get(route('account.show', ['tab' => 'connected']))
        ->assertOk()
        ->assertSee('AI assistants')
        ->assertSee('Claude');

    $intruder = User::factory()->create();
    $this->actingAs($intruder)->delete(route('account.mcp-grants.destroy', $grant))->assertNotFound();

    $this->actingAs($this->user)->delete(route('account.mcp-grants.destroy', $grant))->assertRedirect();

    $this->withToken($token)->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(401);
});

test('notifications are accepted without a body and GET has no stream', function (): void {
    [$token] = mcpAccess($this->user, $this->client);

    $this->withToken($token)
        ->postJson(route('api.mcp'), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])
        ->assertStatus(202);

    $this->withToken($token)->get(route('api.mcp.stream'))->assertStatus(405);
});

test('a team connection reaches every team site, follows team roles and stops when the person leaves', function (): void {
    $owner = User::factory()->create();
    $team = app(App\Services\TeamService::class)->create($owner, 'Acme Agency');
    $team->members()->attach($this->user->id, ['role' => App\Enums\TeamRole::Viewer]);
    $teamSite = Site::factory()->for($owner)->create(['slug' => 'team-shop', 'team_id' => $team->id]);
    Environment::factory()->for($teamSite)->create(['slug' => 'develop', 'type' => 'development', 'deploy_mode' => 'auto', 'status' => 'active']);

    [$verifier, $challenge] = pkcePair();
    $params = [
        'response_type' => 'code', 'client_id' => $this->client->client_id, 'redirect_uri' => MCP_REDIRECT,
        'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 's',
    ];

    $this->actingAs($this->user)->get(route('mcp.oauth.authorize', $params))->assertSee('Acme Agency');

    $location = $this->post(route('mcp.oauth.authorize.decide'), $params + [
        'decision' => 'approve', 'scopes' => ['mcp:read', 'mcp:write'], 'site_mode' => 'team', 'team_id' => $team->id,
    ])->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);
    $token = app(McpOAuthService::class)->exchangeCode($query['code'], $this->client->client_id, MCP_REDIRECT, $verifier)['access_token'];

    expect(McpGrant::sole()->team_id)->toBe($team->id);

    $listed = mcpCall($this, $token, 'list_sites')['structuredContent'];
    expect($listed['team'])->toBe(['name' => 'Acme Agency', 'slug' => $team->slug])
        ->and(collect($listed['sites'])->pluck('slug')->all())->toBe(['team-shop']);

    // A viewer's connection can read but not deploy, whatever scopes it was given.
    expect(mcpCall($this, $token, 'deploy', ['site' => 'team-shop', 'environment' => 'develop'])['isError'])->toBeTrue();

    $team->members()->detach($this->user->id);
    expect(mcpCall($this, $token, 'list_sites')['structuredContent']['sites'])->toBe([]);
});

test('only teams the person belongs to can be connected', function (): void {
    $team = app(App\Services\TeamService::class)->create(User::factory()->create(), 'Not mine');
    [, $challenge] = pkcePair();

    $this->actingAs($this->user)->post(route('mcp.oauth.authorize.decide'), [
        'response_type' => 'code', 'client_id' => $this->client->client_id, 'redirect_uri' => MCP_REDIRECT,
        'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        'decision' => 'approve', 'site_mode' => 'team', 'team_id' => $team->id,
    ])->assertSessionHasErrors('team_id');

    expect(McpGrant::count())->toBe(0);
});

test('personal connections skip sites in teams the person has left', function (): void {
    $owner = User::factory()->create();
    $team = app(App\Services\TeamService::class)->create($owner, 'Old team');
    Site::factory()->for($this->user)->create(['slug' => 'left-behind', 'team_id' => $team->id]);

    [$token] = mcpAccess($this->user, $this->client);

    expect(collect(mcpCall($this, $token, 'list_sites')['structuredContent']['sites'])->pluck('slug')->all())->toBe(['acme']);
});
