<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\UsageSnapshot;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\UsageService;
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
        && $request['DisableCookies'] === false);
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
        && $request['OrderIndex'] === 1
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

    app(App\Services\BunnyCdnService::class)->syncDrupalDynamicPaths($site);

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

test('real usage collection uses bunny statistics for visits bandwidth and cache hit ratio', function (): void {
    config([
        'lifna.provisioning_driver' => 'real',
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake([
        'https://api.bunny.net/statistics*' => Http::response([
            'TotalRequestsServed' => 4321,
            'UniqueVisitors' => 987,
            'TotalBandwidthUsed' => 10485760,
            'CacheHitRate' => 84.35,
        ]),
    ]);

    $record = app(UsageService::class)->collectUsage($site);
    $snapshot = UsageSnapshot::where('site_id', $site->id)->first();

    expect($record->visits)->toBe(4321)
        ->and($record->unique_visitors)->toBe(987)
        ->and($record->bandwidth_bytes)->toBe(10485760)
        ->and($snapshot->visits)->toBe(4321)
        ->and($snapshot->unique_visitors)->toBe(987)
        ->and($snapshot->bandwidth_bytes)->toBe(10485760)
        ->and($snapshot->cache_hit_ratio)->toBe(84.35);
});

test('bunny usage limits are based on unique visitors instead of cdn requests', function (): void {
    config([
        'lifna.provisioning_driver' => 'real',
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'status' => 'active',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'demo.b-cdn.net',
    ]);

    Http::fake([
        'https://api.bunny.net/statistics*' => Http::response([
            'TotalRequestsServed' => config('lifna.usage_limits.visits') + 15000,
            'UniqueVisitors' => 1000,
            'TotalBandwidthUsed' => 10485760,
            'CacheHitRate' => 84.35,
        ]),
    ]);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->visits)->toBe(config('lifna.usage_limits.visits') + 15000)
        ->and($record->unique_visitors)->toBe(1000)
        ->and($record->visits_warning)->toBeFalse()
        ->and($record->over_limit)->toBeFalse()
        ->and($site->fresh()->status)->toBe('active');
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
        ->assertSee('CDN request report')
        ->assertSee('Requests this month')
        ->assertSee('250')
        ->assertSee('Requests in range')
        ->assertSee('150')
        ->assertSee('Visitors this month')
        ->assertSee('95')
        ->assertSee('Visitors in range')
        ->assertSee('55')
        ->assertSee('Cache hit ratio')
        ->assertSee('82.4%')
        ->assertSee('lifna-cache-hit-chart', false);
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
        ->assertSee('CDN billing')
        ->assertSee('100 GB')
        ->assertSee('26 GB')
        ->assertSee('£0.05/GB')
        ->assertSee('£1.30');
});
