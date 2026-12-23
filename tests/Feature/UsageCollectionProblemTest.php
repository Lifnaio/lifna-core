<?php

declare(strict_types=1);

use App\Exceptions\LocalDockerDisabledException;
use App\Jobs\CollectUsageJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use App\Models\UsageRecord;
use App\Models\UsageSnapshot;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\UsageService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function liveCdnSite(array $attributes = []): Site
{
    $site = Site::factory()->for(User::factory()->create())->create([
        'status' => 'active', 'db_driver' => 'sqlite', 'bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 12345, ...$attributes,
    ]);
    Environment::factory()->for($site)->create([
        'type' => 'production', 'slug' => 'main', 'server_path' => 'volume', 'last_deploy_at' => now()->subWeek(),
    ]);

    return $site;
}

function usageMeasuredAt(Site $site, DateTimeInterface $at, int $visits = 10): UsageRecord
{
    return UsageRecord::create([
        'site_id' => $site->id, 'period' => $at->format('Y-m'), 'visits' => $visits, 'bandwidth_bytes' => $visits * 1024 ** 2, 'recorded_at' => $at,
    ]);
}

/** @param array<string, int|null> $bytesByEnv null for an environment that cannot be reached */
function bindUsageProvisioner(array $bytesByEnv): void
{
    app()->instance(SiteProvisioningService::class, new class($bytesByEnv) extends MockSiteProvisioningService
    {
        /** @param array<string, int|null> $bytesByEnv */
        public function __construct(private readonly array $bytesByEnv) {}

        public function runUsageCommand(Environment $env, array $argv): array
        {
            $bytes = $this->bytesByEnv[$env->slug] ?? throw new LocalDockerDisabledException;

            return ['success' => true, 'output' => "{$bytes}\t{$argv[2]}\n", 'exit_code' => 0];
        }
    });
}

function fakeBunnyTraffic(array $pullZone = ['EnableLogging' => true], int $logStatus = 404): void
{
    Http::fake([
        'https://api.bunny.net/statistics*' => Http::response(['TotalRequestsServed' => 500, 'TotalBandwidthUsed' => 7340032]),
        'https://api.bunny.net/pullzone/12345' => Http::response($pullZone),
        'https://logging.bunnycdn.com/*' => Http::response('', $logStatus),
    ]);
}

beforeEach(function (): void {
    $this->travelTo('2026-12-23 15:20:00');
    config([
        'lifna.bunny.enabled' => true, 'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net', 'lifna.bunny.logging_url' => 'https://logging.bunnycdn.com',
    ]);
});

test('an environment that cannot be reached does not lose the traffic or the other environments', function (): void {
    config(['lifna.provisioning_driver' => 'real']);
    $site = liveCdnSite();
    Environment::factory()->for($site)->create(['type' => 'update', 'slug' => 'security-1', 'server_path' => 'gone']);
    bindUsageProvisioner(['main' => 1048576]);
    fakeBunnyTraffic();

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->bandwidth_bytes)->toBe(7340032)
        ->and($record->files_size_bytes)->toBe(1048576)
        ->and($record->db_size_bytes)->toBe(1048576);
});

test('storage keeps its last measured size when production cannot be reached', function (): void {
    config(['lifna.provisioning_driver' => 'real']);
    $site = liveCdnSite();
    UsageSnapshot::create(['site_id' => $site->id, 'recorded_at' => now()->subDay()->startOfDay(), 'db_size_bytes' => 300, 'files_size_bytes' => 900]);
    bindUsageProvisioner([]);
    fakeBunnyTraffic();

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->db_size_bytes)->toBe(300)->and($record->files_size_bytes)->toBe(900);
});

test('a pull zone with logging off is reported instead of counted as zero visitors', function (): void {
    config(['lifna.provisioning_driver' => 'real']);
    $site = liveCdnSite();
    bindUsageProvisioner(['main' => 1048576]);
    fakeBunnyTraffic(['EnableLogging' => false]);

    app(UsageService::class)->collectUsage($site);

    expect(SiteVisitorDay::where('site_id', $site->id)->count())->toBe(0)
        ->and($site->fresh()->bunny_last_error)->toContain('logging is turned off');
    $this->actingAs($site->user)->get(route('sites.usage', $site->slug))->assertOk()
        ->assertSee('data-usage-problem="cdn-failing"', false)->assertSee('Not counted');
});

test('usage page says when bunny is not connected', function (): void {
    config(['lifna.bunny.api_key' => null]);
    $site = liveCdnSite();
    usageMeasuredAt($site, now(), 0);
    UsageSnapshot::create(['site_id' => $site->id, 'recorded_at' => now()->startOfDay(), 'db_size_bytes' => 0, 'files_size_bytes' => 0, 'visits' => 0, 'bandwidth_bytes' => 0]);

    $this->actingAs($site->user)->get(route('sites.usage', $site->slug))->assertOk()
        ->assertSee('data-usage-problem="cdn-not-connected"', false)
        ->assertSee('use has not been measured yet')
        ->assertDontSee('0 MB');
});

test('usage page says when measurement never started or has stopped', function (): void {
    $site = liveCdnSite();
    $page = fn () => $this->actingAs($site->user)->get(route('sites.usage', $site->slug))->assertOk();

    $page()->assertSee('data-usage-problem="not-started"', false)->assertDontSee('0 MB used');

    $record = usageMeasuredAt($site, now()->subDays(4));
    $page()->assertSee('data-usage-problem="stopped"', false)->assertSee('19 Dec 2026 at 15:20 UTC');

    $record->update(['recorded_at' => now()]);
    SiteVisitorDay::create(['site_id' => $site->id, 'date' => now()->toDateString(), 'unique_visitors' => 0, 'synced_at' => now()]);
    $page()->assertDontSee('data-usage-problem', false);
});

test('opening the usage page queues one measurement when the last is stale', function (): void {
    config(['lifna.provisioning_driver' => 'real']);
    Queue::fake();
    $site = liveCdnSite();
    $page = fn () => $this->actingAs($site->user)->get(route('sites.usage', $site->slug))->assertOk();

    $page();
    $page();
    Queue::assertPushedOn('usage', CollectUsageJob::class);
    Queue::assertPushed(CollectUsageJob::class, 1);

    usageMeasuredAt($site, now());
    $this->travel(20)->minutes();
    $page();
    Queue::assertPushed(CollectUsageJob::class, 1);
});

test('a live install left on the mock driver never invents usage figures', function (): void {
    config(['lifna.bunny.api_key' => null]);
    app()->detectEnvironment(fn (): string => 'production');
    $site = liveCdnSite(['bunny_cdn_enabled' => false]);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->visits)->toBe(0)
        ->and($record->unique_visitors)->toBeNull()
        ->and($record->bandwidth_bytes)->toBe(0)
        ->and($record->files_size_bytes)->toBe(0);
});

test('a site on a Pod is measured for real whatever the local driver is', function (): void {
    $site = liveCdnSite();
    $site->environments()->update(['server_id' => App\Models\Server::factory()->create()->id]);
    bindUsageProvisioner(['main' => 2097152]);
    fakeBunnyTraffic();

    $record = app(UsageService::class)->collectUsage($site->refresh());

    expect($site->runsOnPods())->toBeTrue()
        ->and($record->files_size_bytes)->toBe(2097152)
        ->and($record->visits)->toBe(500);
});

test('made-up traffic left by the mock driver is cleared at the next real measurement', function (): void {
    config(['lifna.bunny.api_key' => null]);
    app()->detectEnvironment(fn (): string => 'production');
    $site = liveCdnSite(['bunny_cdn_enabled' => false]);
    UsageRecord::create(['site_id' => $site->id, 'period' => now()->format('Y-m'), 'visits' => 3747, 'unique_visitors' => 14368, 'bandwidth_bytes' => 1048576, 'recorded_at' => now()]);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->visits)->toBe(0)
        ->and($record->unique_visitors)->toBeNull()
        ->and($record->bandwidth_bytes)->toBe(0);
});
