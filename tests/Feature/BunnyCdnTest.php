<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use App\Models\UsageSnapshot;
use App\Models\User;
use App\Services\BunnyCdnService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\UsageService;
use App\Services\VisitorCountService;
use Illuminate\Support\Facades\Http;

test('site owner can enable bunny cdn for a site', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
        'lifna.bunny.zone_prefix' => 'lifna-test',
    ]);

    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'slug' => 'demo-site',
        'billing_status' => 'active',
    ]);
    Environment::factory()->for($site)->create([
        'type' => 'production',
        'slug' => 'main',
        'url' => 'https://demo-site.lifna.io',
    ]);

    Http::fake(function ($request) use ($site) {
        if ($request->method() === 'POST' && $request->url() === 'https://api.bunny.net/pullzone') {
            return Http::response([
                'Id' => 98765,
                'Name' => 'lifna-test-demo-site-' . $site->id,
                'Hostnames' => [
                    ['Value' => 'lifna-test-demo-site.b-cdn.net'],
                ],
            ], 201);
        }

        if ($request->method() === 'GET' && $request->url() === 'https://api.bunny.net/pullzone/98765') {
            return Http::response([
                'DisableCookies' => false,
                'EdgeRules' => [],
            ]);
        }

        return Http::response([], 204);
    });

    $this->actingAs($user)
        ->post(route('sites.cdn.enable', $site->slug))
        ->assertRedirect()
        ->assertSessionHas('success');

    $site->refresh();

    expect($site->bunny_cdn_enabled)->toBeTrue()
        ->and($site->bunny_pull_zone_id)->toBe(98765)
        ->and($site->bunny_cdn_hostname)->toBe('lifna-test-demo-site.b-cdn.net')
        ->and(Action::where('site_id', $site->id)->where('type', 'cdn')->where('status', 'success')->exists())->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone'
        && $request->hasHeader('AccessKey', 'test-bunny-key')
        && $request['Name'] === 'lifna-test-demo-site-' . $site->id
        && $request['OriginUrl'] === 'https://demo-site.lifna.io'
        && $request['OriginHostHeader'] === 'demo-site.lifna.io'
        && $request['DisableCookies'] === false
        && $request['EnableSmartCache'] === false
        && $request['IgnoreQueryStrings'] === false
        && $request['CacheControlMaxAgeOverride'] === -1
        && in_array('SSESS' . substr(hash('sha256', 'demo-site.lifna.io'), 0, 32), $request['CookieVaryParameters'], true));

    expect($site->bunny_cache_defaults_at)->not->toBeNull();
});

test('site owner must activate billing before enabling bunny cdn', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    Http::fake();

    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'free',
        'trial_ends_at' => now()->addDays(10),
    ]);

    $this->actingAs($user)
        ->post(route('sites.cdn.enable', $site->slug))
        ->assertRedirect()
        ->assertSessionHasErrors('billing');

    expect($site->fresh()->hasBunnyCdn())->toBeFalse()
        ->and(Action::where('site_id', $site->id)->where('type', 'cdn')->exists())->toBeFalse();

    Http::assertNothingSent();
});

test('site owner can purge bunny cdn cache', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake(fn () => Http::response([], 204));

    $this->actingAs($user)
        ->post(route('sites.cdn.purge', $site->slug))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(Action::where('site_id', $site->id)->where('type', 'cdn')->where('status', 'success')->exists())->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache'
        && $request->hasHeader('AccessKey', 'test-bunny-key'));
});

test('a failed edge rule sync still purges the bunny cache', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'acme.b-cdn.net',
    ]);

    Http::fake(fn ($request) => match (true) {
        $request->method() === 'GET' => Http::response(['DisableCookies' => false, 'EdgeRules' => []]),
        str_ends_with((string) $request->url(), '/edgerules/addOrUpdate') => Http::response(['Message' => 'Order index must be unique'], 400),
        default => Http::response([], 204),
    });

    $result = app(App\Services\CdnPurgeService::class)->purgeSite($site);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache');
    expect($result['attempted'])->toBeTrue()
        ->and($result['success'])->toBeFalse()
        ->and($result['message'])->toContain('Bunny CDN cache purged, but the edge rule sync failed')
        ->and($site->fresh()->bunny_last_error)->not->toBeNull();
});

test('tenant purge webhook clears bunny cdn without exposing bunny key to drupal', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake(fn () => Http::response([], 204));

    $this->postJson(route('api.lifna.cdn.purge', ['site' => $site->id]), [], [
        'Authorization' => 'Bearer ' . $site->cdnPurgeToken(),
    ])->assertOk()
        ->assertJson(['attempted' => true]);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache'
        && $request->hasHeader('AccessKey', 'test-bunny-key'));
});

test('tenant purge webhook rejects invalid tokens', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
    ]);

    Http::fake();

    $this->postJson(route('api.lifna.cdn.purge', ['site' => $site->id]), [], [
        'Authorization' => 'Bearer wrong-token',
    ])->assertForbidden();

    Http::assertNothingSent();
});

test('tenant purge webhook rejects another site token', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
    ]);
    $otherSite = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 67890,
    ]);

    Http::fake();

    $this->postJson(route('api.lifna.cdn.purge', ['site' => $site->id]), [], [
        'Authorization' => 'Bearer ' . $otherSite->cdnPurgeToken(),
    ])->assertForbidden();

    Http::assertNothingSent();
});

test('production cache clear also purges bunny cdn cache', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);
    $env = Environment::factory()->for($site)->create([
        'type' => 'production',
        'slug' => 'main',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            return [
                'success' => $command === 'cache:rebuild',
                'output' => 'cache rebuilt',
                'exit_code' => $command === 'cache:rebuild' ? 0 : 1,
            ];
        }
    });

    Http::fake(function ($request) {
        if ($request->method() === 'GET' && $request->url() === 'https://api.bunny.net/pullzone/12345') {
            return Http::response([
                'DisableCookies' => true,
                'EdgeRules' => [],
            ]);
        }

        return Http::response([], 204);
    });

    $this->actingAs($user)
        ->post(route('environments.clear-cache', [$site->slug, $env->slug]))
        ->assertRedirect();

    $action = Action::where('site_id', $site->id)->where('type', 'cache_clear')->first();

    expect($action)->not->toBeNull()
        ->and($action->status)->toBe('success')
        ->and($action->log)->toContain('Bunny CDN cache purged, including Drupal session paths.');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache');
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && str_starts_with((string) $request->url(), 'https://api.bunny.net/purge?')
        && str_contains((string) $request->url(), rawurlencode('https://demo.b-cdn.net/user/login')));
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345'
        && $request['DisableCookies'] === false);
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && $request['ActionType'] === 3
        && $request['ActionParameter1'] === '0'
        && ! array_key_exists('OrderIndex', $request->data())
        && $request['Triggers'][0]['PatternMatches'] === [
            '*://*/user*',
            '*://*/admin*',
            '*://*/system/ajax*',
            '*://*/cart*',
            '*://*/checkout*',
        ]
        && $request['ExtraActions'][0]['ActionType'] === 16
        && $request['ExtraActions'][0]['ActionParameter1'] === '0');
});

test('bunny cdn sync keeps cookies and bypasses drupal dynamic paths', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake(function ($request) {
        if ($request->method() === 'GET' && $request->url() === 'https://api.bunny.net/pullzone/12345') {
            return Http::response([
                'DisableCookies' => true,
                'EdgeRules' => [],
            ]);
        }

        return Http::response([], 204);
    });

    app(BunnyCdnService::class)->syncDrupalDynamicPaths($site);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345'
        && $request['DisableCookies'] === false);
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && $request['Description'] === 'Lifna Drupal dynamic path cache bypass'
        && $request['ActionType'] === 3
        && $request['ActionParameter1'] === '0'
        && $request['Triggers'][0]['PatternMatches'] === [
            '*://*/user*',
            '*://*/admin*',
            '*://*/system/ajax*',
            '*://*/cart*',
            '*://*/checkout*',
        ]);
});

test('bunny cdn sync passes the visitor hostname to the origin', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake(fn ($request) => $request->method() === 'GET'
        ? Http::response(['DisableCookies' => false, 'EdgeRules' => []])
        : Http::response([], 204));

    app(BunnyCdnService::class)->syncDrupalDynamicPaths($site);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && $request['Description'] === 'Lifna forwarded host'
        && $request['ActionType'] === 6
        && $request['ActionParameter1'] === 'X-Lifna-Host'
        && $request['ActionParameter2'] === '%{Url.Hostname}'
        && $request['Triggers'][0]['PatternMatches'] === ['*://*/*']);
});

test('bunny cdn sync lets bunny number new edge rules, so none can clash', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'acme.b-cdn.net',
    ]);

    Http::fake(fn ($request) => $request->method() === 'GET'
        ? Http::response(['DisableCookies' => false, 'EdgeRules' => [
            ['Guid' => 'other-0', 'Description' => 'Acme custom header', 'ActionType' => 6, 'OrderIndex' => 0, 'Triggers' => []],
            ['Guid' => 'other-2', 'Description' => 'Acme block', 'ActionType' => 4, 'OrderIndex' => 2, 'Triggers' => []],
        ]])
        : Http::response([], 204));

    app(BunnyCdnService::class)->syncDrupalDynamicPaths($site);

    $sent = collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn ($request): bool => $request->method() === 'POST' && str_ends_with((string) $request->url(), '/edgerules/addOrUpdate'))
        ->mapWithKeys(fn ($request): array => [$request['Description'] => $request->data()['OrderIndex'] ?? null]);

    expect($sent->keys()->all())->toContain('Lifna forwarded host', 'Lifna Drupal HTML browser cache bypass')
        // Bunny gives a rule sent without an index the next free one; any number Lifna picks can clash.
        ->and($sent->filter(fn ($index): bool => $index !== null)->all())->toBe([]);
});

test('bunny cdn sync keeps an existing edge rule at its order index', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'acme.b-cdn.net',
    ]);

    Http::fake(fn ($request) => $request->method() === 'GET'
        ? Http::response(['DisableCookies' => false, 'EdgeRules' => [
            ['Guid' => 'old-forwarded', 'Description' => 'Lifna forwarded host', 'ActionType' => 6, 'ActionParameter1' => 'X-Old', 'OrderIndex' => 7, 'Triggers' => []],
        ]])
        : Http::response([], 204));

    app(BunnyCdnService::class)->syncDrupalDynamicPaths($site);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request['Description'] === 'Lifna forwarded host'
        && $request['Guid'] === 'old-forwarded'
        && $request['OrderIndex'] === 7
        && $request['ActionParameter1'] === 'X-Lifna-Host');
});

test('bunny cdn sync bypasses the cache for any drupal session cookie', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake(fn ($request) => $request->method() === 'GET'
        ? Http::response(['DisableCookies' => false, 'EdgeRules' => []])
        : Http::response([], 204));

    app(BunnyCdnService::class)->syncDrupalDynamicPaths($site);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && $request['Description'] === 'Lifna Drupal session cache bypass'
        && $request['ActionType'] === 3
        && $request['ActionParameter1'] === '0'
        && $request['Triggers'][0]['Type'] === 1
        && $request['Triggers'][0]['Parameter1'] === 'Cookie'
        && $request['Triggers'][0]['PatternMatches'] === ['*SESS*']
        && $request['ExtraActions'][0]['ActionType'] === 16);
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && $request['Description'] === 'Lifna Drupal HTML browser cache bypass'
        && $request['ActionType'] === 16
        && $request['ActionParameter1'] === '0'
        && $request['Triggers'][0]['Type'] === 2
        && $request['Triggers'][0]['Parameter1'] === 'Content-Type'
        && $request['Triggers'][0]['PatternMatches'] === ['text/html*']);
});

test('bunny cdn sync leaves matching edge rules alone even when bunny echoes empty parameters', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    $bunny = app(BunnyCdnService::class);
    $live = array_map(function (array $rule): array {
        $rule['Guid'] = 'guid-' . $rule['Description'];
        $rule['OrderIndex'] = 7;
        $rule['Triggers'][0]['Parameter1'] ??= '';

        return $rule;
    }, array_values($bunny->drupalEdgeRules()));

    Http::fake(fn () => Http::response(['DisableCookies' => false, 'EdgeRules' => $live]));

    $bunny->syncDrupalDynamicPaths($site);

    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
});

test('cdn cache defaults command adds missing edge rules to sites that already opted in', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
        'bunny_cache_defaults_at' => now()->subDay(),
    ]);
    $bunny = app(BunnyCdnService::class);
    $live = $bunny->cachingDefaults($site) + [
        'DisableCookies' => false,
        'EdgeRules' => [$bunny->drupalEdgeRules()['Lifna Drupal dynamic path cache bypass']],
    ];

    Http::fake(fn ($request) => $request->method() === 'GET'
        ? Http::response($live)
        : Http::response([], 204));

    $this->artisan('lifna:cdn-cache-defaults')->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && $request['Description'] === 'Lifna Drupal session cache bypass');
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && $request['Description'] === 'Lifna Drupal dynamic path cache bypass');
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache');
});

test('applying cache defaults updates only the pull zone settings that differ', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
        'lifna.bunny.origin_shield_zone' => 'FR',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);
    $bunny = app(BunnyCdnService::class);
    $live = array_merge($bunny->cachingDefaults($site), [
        'EnableSmartCache' => true,
        'IgnoreQueryStrings' => true,
        'CookieVaryParameters' => [],
    ]);

    Http::fake(function ($request) use ($live) {
        if ($request->method() === 'GET') {
            return Http::response($live);
        }

        return Http::response([], 204);
    });

    $diff = $bunny->applyCachingDefaults($site);

    expect(array_keys($diff))->toBe(['EnableSmartCache', 'IgnoreQueryStrings', 'CookieVaryParameters'])
        ->and($site->fresh()->bunny_cache_defaults_at)->not->toBeNull();

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345'
        && $request['EnableSmartCache'] === false
        && $request['IgnoreQueryStrings'] === false
        && ! isset($request['EnableOriginShield'])
        && in_array('SSESS' . substr(hash('sha256', 'demo.b-cdn.net'), 0, 32), $request['CookieVaryParameters'], true));
});

test('drupal session cookie names cover every host the site answers on', function (): void {
    config(['lifna.domain' => 'lifna.io']);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
        'custom_domain' => 'www.example.com',
    ]);

    $names = app(BunnyCdnService::class)->drupalSessionCookieNames($site);

    foreach (['demo.lifna.io', 'demo.b-cdn.net', 'www.example.com'] as $host) {
        expect($names)->toContain('SSESS' . substr(hash('sha256', $host), 0, 32))
            ->toContain('SESS' . substr(hash('sha256', $host), 0, 32));
    }
});

test('routine cdn sync leaves caching settings alone until the site opts in', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake(function ($request) {
        if ($request->method() === 'GET') {
            return Http::response(['DisableCookies' => false, 'IgnoreQueryStrings' => true, 'EdgeRules' => []]);
        }

        return Http::response([], 204);
    });

    app(BunnyCdnService::class)->syncDrupalDynamicPaths($site);

    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345'
        && $request->method() === 'POST');

    $site->update(['bunny_cache_defaults_at' => now()]);
    app(BunnyCdnService::class)->syncDrupalDynamicPaths($site->fresh());

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345'
        && $request->method() === 'POST'
        && $request['IgnoreQueryStrings'] === false);
});

test('cdn cache defaults command dry run changes nothing', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake(fn () => Http::response(['IgnoreQueryStrings' => true]));

    $this->artisan('lifna:cdn-cache-defaults', ['--site' => 'demo', '--dry-run' => true])
        ->expectsOutputToContain('IgnoreQueryStrings: false')
        ->assertSuccessful();

    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    expect($site->fresh()->bunny_cache_defaults_at)->toBeNull();
});

test('cdn cache defaults command applies settings and refreshes drupal', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active']);

    $provisioner = new class extends MockSiteProvisioningService
    {
        /** @var array<int, string> */
        public array $calls = [];

        public function repairRuntimeConfig(Environment $env): array
        {
            $this->calls[] = 'repair';

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->calls[] = $command;

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    Http::fake(function ($request) {
        if ($request->method() === 'GET') {
            return Http::response(['DisableCookies' => false, 'IgnoreQueryStrings' => true, 'EdgeRules' => []]);
        }

        return Http::response([], 204);
    });

    $this->artisan('lifna:cdn-cache-defaults', ['--site' => 'demo'])->assertSuccessful();

    expect($site->fresh()->bunny_cache_defaults_at)->not->toBeNull()
        ->and($provisioner->calls)->toBe(['repair', 'cache:rebuild']);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache');
});

test('cdn cache defaults command leaves sites that already match alone', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'slug' => 'demo',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
        'bunny_cache_defaults_at' => now()->subDay(),
    ]);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active']);
    $bunny = app(BunnyCdnService::class);
    $live = $bunny->cachingDefaults($site) + [
        'DisableCookies' => false,
        'EdgeRules' => array_values($bunny->drupalEdgeRules()),
    ];

    $provisioner = new class extends MockSiteProvisioningService
    {
        public bool $repaired = false;

        public function repairRuntimeConfig(Environment $env): array
        {
            $this->repaired = true;

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    Http::fake(fn () => Http::response($live));

    $this->artisan('lifna:cdn-cache-defaults')->assertSuccessful();

    expect($provisioner->repaired)->toBeFalse();
    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
});

function bunnyLogLine(string $ip, string $userAgent, string $path = '/', int $status = 200): string
{
    return implode('|', ['MISS', (string) $status, '1765324800000', '4096', '12345', $ip, '-', "https://demo.b-cdn.net{$path}", 'DE', $userAgent, bin2hex(random_bytes(8)), 'GB']);
}

function bunnyVisitorLog(int $visitors): string
{
    $lines = [];
    foreach (range(1, $visitors) as $i) {
        $ip = '10.' . intdiv($i, 250) . '.' . ($i % 250) . '.0';
        $lines[] = bunnyLogLine($ip, 'Mozilla/5.0 (Macintosh) Safari/605.1.15');
        $lines[] = bunnyLogLine($ip, 'Mozilla/5.0 (Macintosh) Safari/605.1.15', '/about');
        $lines[] = bunnyLogLine($ip, 'Mozilla/5.0 (Macintosh) Safari/605.1.15', '/themes/custom/site/css/style.css');
    }

    return implode("\n", $lines);
}

function configureBunnyForUsage(): void
{
    config([
        'lifna.provisioning_driver' => 'real',
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
        'lifna.bunny.logging_url' => 'https://logging.bunnycdn.com',
    ]);
}

test('real usage collection uses bunny statistics for requests bandwidth and cache hit ratio and logs for visitors', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    configureBunnyForUsage();

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake([
        'https://api.bunny.net/statistics*' => Http::response([
            'TotalRequestsServed' => 4321,
            'TotalBandwidthUsed' => 10485760,
            'CacheHitRate' => 84.35,
        ]),
        'https://logging.bunnycdn.com/' . now()->format('m-d-y') . '/12345.log' => Http::response(bunnyVisitorLog(7)),
        'https://logging.bunnycdn.com/*' => Http::response(bunnyVisitorLog(3)),
    ]);

    $record = app(UsageService::class)->collectUsage($site);
    $snapshot = UsageSnapshot::where('site_id', $site->id)->first();

    expect($record->visits)->toBe(4321)
        ->and($record->unique_visitors)->toBe(13)
        ->and($record->bandwidth_bytes)->toBe(10485760)
        ->and($snapshot->visits)->toBe(4321)
        ->and($snapshot->unique_visitors)->toBe(13)
        ->and($snapshot->bandwidth_bytes)->toBe(10485760)
        ->and($snapshot->cache_hit_ratio)->toBe(84.35)
        ->and(SiteVisitorDay::where('site_id', $site->id)->count())->toBe(3)
        ->and(SiteVisitorDay::where('site_id', $site->id)->whereDate('date', now()->toDateString())->value('page_views'))->toBe(14);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://logging.bunnycdn.com/' . now()->format('m-d-y') . '/12345.log'
        && $request->hasHeader('AccessKey', 'test-bunny-key'));
});

test('bunny usage limits are based on unique visitors instead of cdn requests', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    configureBunnyForUsage();

    $site = Site::factory()->create([
        'status' => 'active',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake([
        'https://api.bunny.net/statistics*' => Http::response([
            'TotalRequestsServed' => config('lifna.usage_limits.visits') + 15000,
            'TotalBandwidthUsed' => 10485760,
            'CacheHitRate' => 84.35,
        ]),
        'https://logging.bunnycdn.com/*' => Http::response(bunnyVisitorLog(10)),
    ]);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->visits)->toBe(config('lifna.usage_limits.visits') + 15000)
        ->and($record->unique_visitors)->toBe(30)
        ->and($record->visits_warning)->toBeFalse()
        ->and($record->over_limit)->toBeFalse()
        ->and($site->fresh()->status)->toBe('active');
});

test('bunny sites without visitor data are not put over their visitor allowance by requests', function (): void {
    configureBunnyForUsage();

    $site = Site::factory()->create([
        'status' => 'active',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake([
        'https://api.bunny.net/statistics*' => Http::response([
            'TotalRequestsServed' => config('lifna.usage_limits.visits') * 3,
            'TotalBandwidthUsed' => 0,
        ]),
        'https://logging.bunnycdn.com/*' => Http::response('Unauthorized', 401),
    ]);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->unique_visitors)->toBeNull()
        ->and($record->visits_warning)->toBeFalse()
        ->and($record->over_limit)->toBeFalse()
        ->and($site->fresh()->status)->toBe('active');
});

test('bunny sites over their visitor allowance are flagged over limit', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    configureBunnyForUsage();
    config(['lifna.usage_limits.visits' => 100]);

    $site = Site::factory()->create([
        'status' => 'active',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);
    SiteVisitorDay::create([
        'site_id' => $site->id,
        'date' => now()->subDays(5)->toDateString(),
        'unique_visitors' => 90,
        'synced_at' => now()->subDays(4),
    ]);

    Http::fake([
        'https://api.bunny.net/statistics*' => Http::response(['TotalRequestsServed' => 50, 'TotalBandwidthUsed' => 0]),
        'https://logging.bunnycdn.com/*' => Http::response(bunnyVisitorLog(5)),
    ]);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->unique_visitors)->toBe(105)
        ->and($record->visits_warning)->toBeTrue()
        ->and($record->over_limit)->toBeTrue();
});

test('bunny log parsing counts one visitor per ip and user agent and skips bots assets and errors', function (): void {
    $chrome = 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0';
    $log = implode("\n", [
        bunnyLogLine('81.2.69.0', $chrome),
        bunnyLogLine('81.2.69.0', $chrome, '/contact'),
        bunnyLogLine('81.2.69.0', 'Mozilla/5.0 (iPhone) Safari/604.1'),
        bunnyLogLine('92.40.1.0', $chrome, '/news?page=2'),
        bunnyLogLine('92.40.2.0', $chrome, '/sites/default/files/hero.jpg'),
        bunnyLogLine('92.40.3.0', $chrome, '/core/misc/drupal.js'),
        bunnyLogLine('92.40.4.0', $chrome, '/logo.svg'),
        bunnyLogLine('92.40.5.0', $chrome, '/missing', 404),
        bunnyLogLine('92.40.6.0', $chrome, '/broken', 503),
        bunnyLogLine('66.249.66.0', 'Mozilla/5.0 (compatible; Googlebot/2.1)'),
        bunnyLogLine('92.40.7.0', 'curl/8.4.0'),
        bunnyLogLine('92.40.8.0', '-'),
        'not a log line',
        '',
    ]);

    expect(app(BunnyCdnService::class)->countVisitorsInLog($log))
        ->toBe(['unique_visitors' => 3, 'page_views' => 4]);
});

test('visitor sync records zero for days bunny has no log and skips finalised days', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    configureBunnyForUsage();

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);
    $finalDate = now()->subDays(2)->startOfDay();
    SiteVisitorDay::create([
        'site_id' => $site->id,
        'date' => $finalDate->toDateString(),
        'unique_visitors' => 42,
        'synced_at' => $finalDate->copy()->addDay()->addHours(3),
    ]);

    Http::fake([
        'https://logging.bunnycdn.com/*' => Http::response('', 404),
        'https://api.bunny.net/pullzone/12345' => Http::response(['EnableLogging' => true]),
    ]);

    expect(app(VisitorCountService::class)->syncRecentDays($site))->toBeNull();

    // Two days of logs, and one check that logging is on.
    Http::assertSentCount(3);
    Http::assertNotSent(fn ($request): bool => str_contains((string) $request->url(), $finalDate->format('m-d-y')));

    expect(SiteVisitorDay::where('site_id', $site->id)->orderBy('date')->pluck('unique_visitors')->all())->toBe([42, 0, 0])
        ->and(app(VisitorCountService::class)->monthlyVisitors($site))->toBe(42);
});

test('usage page labels bunny traffic as cdn requests', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));

    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    UsageSnapshot::create([
        'site_id' => $site->id,
        'recorded_at' => now()->subDay()->startOfDay(),
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'visits' => 100,
        'unique_visitors' => 40,
        'bandwidth_bytes' => 5 * 1024 * 1024,
        'cache_hit_ratio' => 71.2,
    ]);
    UsageSnapshot::create([
        'site_id' => $site->id,
        'recorded_at' => now()->startOfDay(),
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'visits' => 250,
        'unique_visitors' => 95,
        'bandwidth_bytes' => 12 * 1024 * 1024,
        'cache_hit_ratio' => 82.4,
    ]);
    SiteVisitorDay::create(['site_id' => $site->id, 'date' => now()->subDay()->toDateString(), 'unique_visitors' => 40]);
    SiteVisitorDay::create(['site_id' => $site->id, 'date' => now()->toDateString(), 'unique_visitors' => 55]);
    $site->usageRecords()->create([
        'period' => now()->format('Y-m'),
        'visits' => 250,
        'unique_visitors' => 95,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 12 * 1024 * 1024,
        'recorded_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('Counted daily from Bunny CDN logs.')
        ->assertSee('data-usage-chart="visitors"', false)
        // Visitors in range come from the daily log counts (40 + 55), not CDN requests.
        ->assertSee('>95<', false)
        ->assertSee('This month')
        // Bunny bandwidth is a running monthly total: yesterday 5 MB, today 12 MB, so 7 MB today.
        ->assertSee('<td>7.0 MB</td>', false)
        ->assertDontSee('250 requests this month');
});

test('usage page shows cdn billing estimate for bunny sites', function (): void {
    config()->set('lifna.bunny.included_bandwidth_gb', 100);
    config()->set('lifna.bunny.overage_price_pence_per_gb', 5);

    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'active',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);
    $site->usageRecords()->create([
        'period' => now()->format('Y-m'),
        'visits' => 250,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 126 * 1024 * 1024 * 1024,
        'recorded_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertSee('Bunny CDN includes 100 GB a month')
        ->assertSee('26 GB over at £0.05/GB')
        ->assertSee('billed automatically: £1.30 so far');
});

test('purging urls skips one that is on no pull zone and still purges the rest', function (): void {
    config(['lifna.bunny.enabled' => true, 'lifna.bunny.api_key' => 'test-bunny-key', 'lifna.bunny.base_url' => 'https://api.bunny.net']);
    $site = Site::factory()->create(['bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 12345]);
    Http::fake(fn ($request) => str_contains((string) $request->url(), rawurlencode('origin.example'))
        ? Http::response(['Message' => 'The requested Pull Zone was not found'], 404)
        : Http::response([], 204));

    app(BunnyCdnService::class)->purgeUrls($site, ['https://origin.example/user', 'https://www.example.com/user']);

    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), rawurlencode('https://www.example.com/user')));
});

test('purging urls still fails on other bunny errors', function (): void {
    config(['lifna.bunny.enabled' => true, 'lifna.bunny.api_key' => 'test-bunny-key', 'lifna.bunny.base_url' => 'https://api.bunny.net']);
    $site = Site::factory()->create(['bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 12345]);
    Http::fake(fn () => Http::response(['Message' => 'Unauthorized'], 401));

    expect(fn () => app(BunnyCdnService::class)->purgeUrls($site, ['https://www.example.com/user']))
        ->toThrow(RuntimeException::class, 'Unauthorized');
});
