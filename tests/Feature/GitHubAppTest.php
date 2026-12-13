<?php

use App\Models\Site;
use App\Models\User;
use App\Services\GitHubService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

/** Configures the GitHub App with a throwaway key and returns its public key. */
function configureGitHubApp(): string
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $path = storage_path('framework/testing/github-app-' . Str::random(8) . '.pem');
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $pem);

    config()->set('lifna.github.app_id', '123456');
    config()->set('lifna.github.app_slug', 'lifna-test');
    config()->set('lifna.github.app_private_key_path', $path);

    return openssl_pkey_get_details($key)['key'];
}

function githubSite(array $attributes = []): Site
{
    $user = User::factory()->create();
    $user->github_token = 'gho_account_wide';
    $user->save();

    return Site::factory()->for($user)->create([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/shop.git',
        ...$attributes,
    ]);
}

test('sites use a one-hour token scoped to their own repository when the app is installed', function (): void {
    $publicKey = configureGitHubApp();
    $site = githubSite(['git_token' => 'gho_legacy_copy']);

    Http::fake([
        'https://api.github.com/repos/acme/shop/installation' => Http::response(['id' => 42], 200),
        'https://api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_repo_token'], 201),
    ]);

    expect(app(GitHubService::class)->siteToken($site))->toBe('ghs_repo_token')
        ->and($site->fresh()->github_installation_id)->toBe(42);

    Http::assertSent(function (Request $request) use ($publicKey): bool {
        if ($request->url() !== 'https://api.github.com/app/installations/42/access_tokens') {
            return false;
        }

        [$header, $payload, $signature] = explode('.', substr((string) $request->header('Authorization')[0], 7));
        $verified = openssl_verify("{$header}.{$payload}", base64_decode(strtr($signature, '-_', '+/')), $publicKey, OPENSSL_ALGO_SHA256);
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);

        return $verified === 1
            && $claims['iss'] === '123456'
            && $claims['exp'] - $claims['iat'] <= 600
            && $request['repositories'] === ['shop']
            && $request['permissions'] === ['contents' => 'write', 'pull_requests' => 'write', 'checks' => 'read', 'statuses' => 'read'];
    });
});

test('build tokens are read-only and cached apart from write tokens', function (): void {
    configureGitHubApp();
    $site = githubSite(['github_installation_id' => 42]);

    Http::fakeSequence('https://api.github.com/app/installations/42/access_tokens')
        ->push(['token' => 'ghs_read_only'], 201)
        ->push(['token' => 'ghs_read_write'], 201);

    $github = app(GitHubService::class);

    expect($github->siteToken($site, readOnly: true))->toBe('ghs_read_only')
        ->and($github->siteToken($site))->toBe('ghs_read_write')
        ->and($github->siteToken($site, readOnly: true))->toBe('ghs_read_only');

    $permissions = collect(Http::recorded())->map(fn (array $pair): mixed => $pair[0]['permissions'])->all();
    expect($permissions)->toBe([
        ['contents' => 'read'],
        ['contents' => 'write', 'pull_requests' => 'write', 'checks' => 'read', 'statuses' => 'read'],
    ]);
});

test('repository tokens are reused instead of minted on every call', function (): void {
    configureGitHubApp();
    $site = githubSite(['github_installation_id' => 42]);

    Http::fake([
        'https://api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_repo_token'], 201),
    ]);

    $github = app(GitHubService::class);
    $github->siteToken($site);
    $github->siteToken($site);

    Http::assertSentCount(1);
});

test('sites whose repository lacks the app keep using the legacy token', function (): void {
    configureGitHubApp();
    $site = githubSite(['git_token' => 'gho_legacy_copy']);

    Http::fake([
        'https://api.github.com/repos/acme/shop/installation' => Http::response(['message' => 'Not Found'], 404),
    ]);

    expect(app(GitHubService::class)->siteToken($site))->toBe('gho_legacy_copy')
        ->and($site->fresh()->github_installation_id)->toBeNull();
});

test('an uninstalled app falls back to the legacy token and forgets the installation', function (): void {
    configureGitHubApp();
    $site = githubSite(['github_installation_id' => 42]);

    Http::fake([
        'https://api.github.com/app/installations/42/access_tokens' => Http::response(['message' => 'Not Found'], 404),
    ]);

    expect(app(GitHubService::class)->siteToken($site))->toBe('gho_account_wide')
        ->and($site->fresh()->github_installation_id)->toBeNull();
});

test('without the app configured nothing changes and github is not called', function (): void {
    Http::fake();
    $site = githubSite(['git_token' => 'gho_legacy_copy']);

    expect(app(GitHubService::class)->siteToken($site))->toBe('gho_legacy_copy');
    Http::assertNothingSent();
});

test('expired user tokens are refreshed before use', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    $user = User::factory()->create();
    $user->forceFill([
        'github_token' => 'ghu_expired',
        'github_refresh_token' => 'ghr_refresh',
        'github_token_expires_at' => now()->subMinute(),
    ])->save();

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response([
            'access_token' => 'ghu_fresh',
            'refresh_token' => 'ghr_next',
            'expires_in' => 28800,
        ], 200),
    ]);

    expect(app(GitHubService::class)->userToken($user))->toBe('ghu_fresh');

    $user->refresh();
    expect($user->getGithubTokenDecrypted())->toBe('ghu_fresh')
        ->and($user->getGithubRefreshTokenDecrypted())->toBe('ghr_next')
        ->and($user->github_token_expires_at->isFuture())->toBeTrue()
        ->and(DB::table('users')->where('id', $user->id)->value('github_refresh_token'))->not->toBe('ghr_next');

    Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'ghr_refresh');
});

test('the github callback stores the refresh token and expiry from a github app', function (): void {
    config()->set('lifna.github.client_id', 'client-id');
    config()->set('lifna.github.client_secret', 'client-secret');
    $user = User::factory()->create(['github_id' => null]);

    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response([
            'access_token' => 'ghu_user', 'refresh_token' => 'ghr_user', 'expires_in' => 28800,
        ], 200),
        'https://api.github.com/user' => Http::response(['id' => 777, 'login' => 'octocat'], 200),
    ]);

    $this->actingAs($user)
        ->withSession(['github_oauth_state' => 'known-state', 'github_oauth_return_to' => 'account.show'])
        ->get(route('github.callback', ['code' => 'oauth-code', 'state' => 'known-state']))
        ->assertRedirect(route('account.show'));

    $user->refresh();
    expect($user->getGithubTokenDecrypted())->toBe('ghu_user')
        ->and($user->getGithubRefreshTokenDecrypted())->toBe('ghr_user')
        ->and($user->github_token_expires_at)->not->toBeNull();
});

test('returning from an app installation restarts a state-checked github connection', function (): void {
    Http::fake();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('github.callback', ['code' => 'untrusted', 'installation_id' => 42, 'setup_action' => 'install']))
        ->assertRedirect(route('github.connect', ['return_to' => 'sites.create']));

    Http::assertNothingSent();
});

test('importing a repository with the app installed stores the installation instead of a token', function (): void {
    Queue::fake();
    configureGitHubApp();
    config()->set('lifna.github.webhook_secret', 'github-webhook-secret');

    Http::fake([
        'https://api.github.com/repos/example/private-drupal' => Http::response([
            'full_name' => 'example/private-drupal',
            'clone_url' => 'https://github.com/example/private-drupal.git',
            'default_branch' => 'main',
            'private' => true,
        ], 200),
        'https://api.github.com/repos/example/private-drupal/installation' => Http::response(['id' => 99], 200),
    ]);

    $user = User::factory()->create(['account_type' => 'customer', 'github_id' => '1', 'github_connected_at' => now()]);
    $user->assignRole('customer');
    $user->github_token = 'gho_connected_token';
    $user->save();

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Private Drupal',
        'slug' => 'private-drupal-app',
        'type' => 'github',
        'github_repository' => 'example/private-drupal',
    ])->assertRedirect();

    $site = Site::where('slug', 'private-drupal-app')->firstOrFail();
    expect($site->github_installation_id)->toBe(99)
        ->and($site->getGitTokenDecrypted())->toBeNull();

    // The App's webhook covers pushes, so no repository hook is created.
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/hooks'));
});

test('importing a repository without the app installed asks the customer to install it', function (): void {
    Queue::fake();
    configureGitHubApp();

    Http::fake([
        'https://api.github.com/repos/example/private-drupal' => Http::response([
            'full_name' => 'example/private-drupal',
            'clone_url' => 'https://github.com/example/private-drupal.git',
            'default_branch' => 'main',
            'private' => true,
        ], 200),
        'https://api.github.com/repos/example/private-drupal/installation' => Http::response(['message' => 'Not Found'], 404),
    ]);

    $user = User::factory()->create(['account_type' => 'customer', 'github_id' => '1', 'github_connected_at' => now()]);
    $user->assignRole('customer');
    $user->github_token = 'gho_connected_token';
    $user->save();

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Private Drupal',
        'slug' => 'private-drupal-no-app',
        'type' => 'github',
        'github_repository' => 'example/private-drupal',
    ])->assertSessionHasErrors(['github_repository' => 'Install the Lifna GitHub App on this repository first, then choose it again.']);

    expect(Site::where('slug', 'private-drupal-no-app')->exists())->toBeFalse();
});

test('the github app sites command links installed repos and can delete legacy token copies', function (): void {
    configureGitHubApp();
    $onApp = githubSite(['slug' => 'on-app', 'git_token' => 'gho_legacy_copy']);
    $legacy = githubSite(['slug' => 'legacy', 'git_remote_url' => 'https://github.com/acme/other.git', 'git_token' => 'gho_other']);

    Http::fake([
        'https://api.github.com/repos/acme/shop/installation' => Http::response(['id' => 42], 200),
        'https://api.github.com/repos/acme/other/installation' => Http::response(['message' => 'Not Found'], 404),
    ]);

    $this->artisan('lifna:github-app-sites', ['--clear-legacy-tokens' => true])
        ->expectsOutputToContain('on-app: using the GitHub App; legacy token deleted.')
        ->expectsOutputToContain('legacy: App not installed on this repository')
        ->expectsOutputToContain('On the GitHub App: 1. Still on legacy tokens: 1.')
        ->assertSuccessful();

    expect($onApp->fresh()->github_installation_id)->toBe(42)
        ->and($onApp->fresh()->getGitTokenDecrypted())->toBeNull()
        ->and($legacy->fresh()->getGitTokenDecrypted())->toBe('gho_other');
});

test('the app key can come from the environment instead of a file', function (): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $publicKey = openssl_pkey_get_details($key)['key'];
    config()->set('lifna.github.app_id', '123456');
    config()->set('lifna.github.app_slug', 'lifna-test');
    config()->set('lifna.github.app_private_key_path', '/nonexistent/github-app.pem');
    config()->set('lifna.github.app_private_key_base64', base64_encode((string) $pem));
    $site = githubSite(['github_installation_id' => 42]);

    Http::fake([
        'https://api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_from_env_key'], 201),
    ]);

    expect(app(GitHubService::class)->siteToken($site))->toBe('ghs_from_env_key');

    Http::assertSent(function (Request $request) use ($publicKey): bool {
        [$header, $payload, $signature] = explode('.', substr((string) $request->header('Authorization')[0], 7));

        return openssl_verify("{$header}.{$payload}", base64_decode(strtr($signature, '-_', '+/')), $publicKey, OPENSSL_ALGO_SHA256) === 1;
    });
});
