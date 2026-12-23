<?php

use App\Models\Environment;
use App\Models\PerformanceHour;
use App\Models\PerformanceRoute;
use App\Models\Site;
use App\Models\User;
use App\Services\PerformanceService;
use App\Services\SiteSettingsGenerator;

beforeEach(function (): void {
    config()->set('lifna.performance.enabled', true);
});

function performanceEnv(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'canoe', 'email_use_platform_relay' => false]);
    $env = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production']);

    return [$user, $site, $env];
}

function samples(array $rows): string
{
    return implode("\n", array_map(fn (array $row): string => json_encode($row + ['t' => now()->getTimestamp(), 'mem' => 40960, 'status' => 200, 'method' => 'GET']), $rows));
}

test('ingest needs the environment performance key', function (): void {
    [, , $env] = performanceEnv();
    $url = route('api.lifna.performance.store', $env);

    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/x-ndjson'], samples([['ms' => 100, 'path' => '/']]))->assertForbidden();
    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/x-ndjson', 'HTTP_AUTHORIZATION' => 'Bearer ' . $env->errorTrackingKey()], samples([['ms' => 100, 'path' => '/']]))->assertForbidden();
    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/x-ndjson', 'HTTP_AUTHORIZATION' => 'Bearer ' . $env->performanceKey()], samples([['ms' => 100, 'path' => '/']]))
        ->assertStatus(202)
        ->assertJson(['accepted' => 1]);
});

test('ingest is off when performance tracking is disabled', function (): void {
    config()->set('lifna.performance.enabled', false);
    [, , $env] = performanceEnv();

    $this->call('POST', route('api.lifna.performance.store', $env), [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $env->performanceKey()], samples([['ms' => 1, 'path' => '/']]))
        ->assertNotFound();
});

test('samples roll up per hour and per normalised page', function (): void {
    [, , $env] = performanceEnv();
    $service = app(PerformanceService::class);

    $service->ingest($env, samples([
        ['ms' => 120, 'path' => '/node/12'],
        ['ms' => 180, 'path' => '/node/13'],
        ['ms' => 2400, 'path' => '/search', 'status' => 500],
        ['ms' => 90, 'path' => '/'],
    ]) . "\nnot json\n");
    $service->ingest($env, samples([['ms' => 60, 'path' => '/node/14']]));

    $hour = PerformanceHour::sole();
    expect($hour->requests)->toBe(5)
        ->and($hour->total_ms)->toBe(2850)
        ->and($hour->max_ms)->toBe(2400)
        ->and($hour->server_errors)->toBe(1)
        ->and(array_sum($hour->histogram))->toBe(5)
        ->and(PerformanceRoute::where('path', '/node/{id}')->sole()->requests)->toBe(3);
});

test('summary reports percentiles, error rate and slowest pages', function (): void {
    [, , $env] = performanceEnv();
    $service = app(PerformanceService::class);
    $rows = [];
    for ($i = 0; $i < 18; $i++) {
        $rows[] = ['ms' => 80, 'path' => '/'];
    }
    $rows[] = ['ms' => 1800, 'path' => '/views/report'];
    $rows[] = ['ms' => 1900, 'path' => '/views/report'];
    $rows[] = ['ms' => 2100, 'path' => '/views/report', 'status' => 503];
    $service->ingest($env, samples($rows));

    $summary = $service->summary($env);

    expect($summary['requests'])->toBe(21)
        ->and($summary['p50_ms'])->toBeLessThanOrEqual(100)
        ->and($summary['p95_ms'])->toBeGreaterThan(1500)
        ->and($summary['error_rate'])->toEqualWithDelta(1 / 21, 0.0001)
        ->and($summary['series'])->toHaveCount(24)
        ->and($summary['slowest'][0]['path'])->toBe('/views/report')
        ->and($summary['slowest'][0]['avg_ms'])->toBe(1933);
});

test('paths lose IDs and tokens but keep their shape', function (): void {
    $service = app(PerformanceService::class);

    expect($service->normalisePath('/node/42/edit?destination=/admin'))->toBe('/node/{id}/edit')
        ->and($service->normalisePath('/user/reset/7/1734280000/Fh3kd9sl2KdlsQ0s8dksl1ksd0wP'))->toBe('/user/reset/{id}/{id}/{token}')
        ->and($service->normalisePath('/about-us'))->toBe('/about-us');
});

test('a percentile is read back from the histogram', function (): void {
    $service = app(PerformanceService::class);
    $histogram = array_fill(0, count(PerformanceService::BUCKETS_MS) + 1, 0);
    $histogram[1] = 10;

    expect($service->percentile($histogram, 0.5, 100))->toBe(75)
        ->and($service->percentile(array_fill(0, 13, 0), 0.5, 0))->toBeNull()
        ->and(PerformanceService::formatDuration(1530))->toBe('1.5 s')
        ->and(PerformanceService::formatDuration(240))->toBe('240 ms');
});

test('lifna.settings.php boots the recorder only when tracking is on', function (): void {
    [, , $env] = performanceEnv();
    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain('Lifna\\Performance\\Recorder::boot')
        ->and($out)->toContain("/api/lifna/v1/environments/{$env->id}/performance")
        ->and($out)->toContain($env->performanceKey());

    config()->set('lifna.performance.enabled', false);
    expect((new SiteSettingsGenerator)->generate($env->fresh()->load('site')))->not->toContain('performance/recorder.php');
});

test('the performance tab and overview card show the numbers', function (): void {
    [$user, $site, $env] = performanceEnv();
    app(PerformanceService::class)->ingest($env, samples([
        ['ms' => 300, 'path' => '/blog'], ['ms' => 320, 'path' => '/blog'], ['ms' => 340, 'path' => '/blog'],
    ]));

    $this->actingAs($user)->get(route('environments.performance', [$site->slug, $env->slug]))
        ->assertRedirect(route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'performance']));

    $this->actingAs($user)->get(route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'performance']))
        ->assertOk()
        ->assertSee('Slowest pages')
        ->assertSee('/blog')
        ->assertSee('320 ms');

    $this->actingAs($user)->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('data-performance-summary', false)
        ->assertSee('Slowest page:');
});

test('the performance tab is hidden when tracking is off', function (): void {
    config()->set('lifna.performance.enabled', false);
    [$user, $site, $env] = performanceEnv();

    $this->actingAs($user)->get(route('environments.performance', [$site->slug, $env->slug]))->assertNotFound();
});
