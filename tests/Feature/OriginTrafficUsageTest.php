<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use App\Models\UsageRecord;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\UsageService;
use Symfony\Component\Process\Process;

/**
 * @param  array<string, array<string, int>|null>  $countsByDate
 */
function originUsageProvisioner(array $countsByDate, int $filesBytes = 0): MockSiteProvisioningService
{
    return new class($countsByDate, $filesBytes) extends MockSiteProvisioningService
    {
        /** @var list<list<string>> */
        public array $calls = [];

        /** @param array<string, array<string, int>|null> $countsByDate */
        public function __construct(private array $countsByDate, private readonly int $filesBytes) {}

        public function runUsageCommand(Environment $env, array $argv): array
        {
            $this->calls[] = $argv;

            if ($argv[0] === 'du') {
                return ['success' => true, 'output' => "{$this->filesBytes}\t{$argv[2]}\n", 'exit_code' => 0];
            }

            $counts = $this->countsByDate[$argv[2]] ?? null;

            return $counts === null
                ? ['success' => false, 'output' => 'Could not open input file', 'exit_code' => 1]
                : ['success' => true, 'output' => json_encode($counts) . "\n", 'exit_code' => 0];
        }
    };
}

function siteWithoutCdn(): Site
{
    config(['lifna.provisioning_driver' => 'real']);

    $site = Site::factory()->create(['status' => 'active', 'db_driver' => 'sqlite']);
    Environment::factory()->for($site)->create([
        'type' => 'production',
        'slug' => 'main',
        'server_path' => 'lifna-' . $site->slug . '-main-data',
        'last_deploy_at' => now()->subWeek(),
    ]);

    return $site;
}

test('usage without bunny counts visitors page views and bandwidth from the production web server log', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    $site = siteWithoutCdn();

    $day = fn (int $visitors, int $views, int $requests, int $bytes): array => [
        'unique_visitors' => $visitors, 'page_views' => $views, 'requests' => $requests, 'bandwidth_bytes' => $bytes,
    ];
    $provisioner = originUsageProvisioner([
        now()->utc()->subDays(2)->toDateString() => $day(3, 5, 40, 1048576),
        now()->utc()->subDay()->toDateString() => $day(4, 9, 60, 2097152),
        now()->utc()->toDateString() => $day(2, 2, 10, 1048576),
    ], filesBytes: 5242880);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->visits)->toBe(16)
        ->and($record->unique_visitors)->toBe(9)
        ->and($record->bandwidth_bytes)->toBe(4194304)
        ->and($record->files_size_bytes)->toBe(5242880)
        ->and(SiteVisitorDay::where('site_id', $site->id)->count())->toBe(3)
        ->and(SiteVisitorDay::where('site_id', $site->id)->whereDate('date', now()->toDateString())->first()->requests)->toBe(10)
        ->and($provisioner->calls)->toContain(['php', '/usr/local/share/lifna/traffic/count.php', now()->utc()->toDateString()]);
});

test('finished days are not counted again', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    $site = siteWithoutCdn();
    SiteVisitorDay::create([
        'site_id' => $site->id,
        'date' => now()->utc()->subDays(2)->toDateString(),
        'unique_visitors' => 1,
        'page_views' => 1,
        'synced_at' => now(),
    ]);

    $provisioner = originUsageProvisioner([
        now()->utc()->subDay()->toDateString() => ['unique_visitors' => 1, 'page_views' => 1, 'requests' => 1, 'bandwidth_bytes' => 1],
        now()->utc()->toDateString() => ['unique_visitors' => 1, 'page_views' => 1, 'requests' => 1, 'bandwidth_bytes' => 1],
    ]);
    app()->instance(SiteProvisioningService::class, $provisioner);

    app(UsageService::class)->collectUsage($site);

    $counted = collect($provisioner->calls)->where(0, 'php')->pluck(2)->all();
    expect($counted)->toBe([now()->utc()->subDay()->toDateString(), now()->utc()->toDateString()]);
});

test('a runner without the traffic log keeps the last traffic figures and stops asking', function (): void {
    $this->travelTo(now()->startOfMonth()->addDays(15)->setTime(12, 0));
    $site = siteWithoutCdn();
    UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => 42,
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 1048576,
        'recorded_at' => now(),
    ]);

    $provisioner = originUsageProvisioner([]);
    app()->instance(SiteProvisioningService::class, $provisioner);

    $record = app(UsageService::class)->collectUsage($site);

    expect($record->visits)->toBe(42)
        ->and($record->bandwidth_bytes)->toBe(1048576)
        ->and(collect($provisioner->calls)->where(0, 'php')->count())->toBe(1)
        ->and(SiteVisitorDay::where('site_id', $site->id)->count())->toBe(0);
});

test('the runner image keeps a daily traffic log and ships the counter', function (): void {
    $dockerfile = file_get_contents(base_path('docker/drupal-runner/Dockerfile'));
    $conf = file_get_contents(base_path('docker/drupal-runner/traffic/lifna-traffic.conf'));

    expect($dockerfile)->toContain('COPY traffic/ /usr/local/share/lifna/traffic/')
        ->toContain('Include conf-available/lifna-traffic.conf')
        ->and($conf)->toContain('rotatelogs /var/log/lifna/traffic-%Y-%m-%d.log 86400');
});

test('the traffic counter counts pages like the bunny log parser and skips health checks bots and assets', function (): void {
    $dir = sys_get_temp_dir() . '/lifna-traffic-' . uniqid();
    mkdir($dir);
    $date = gmdate('Y-m-d');
    $line = fn (string $peer, string $forwarded, string $method, int $status, int $bytes, string $agent, string $path): string => implode("\t", ['1', $peer, $forwarded, $method, (string) $status, (string) $bytes, $agent, $path]);
    file_put_contents("{$dir}/traffic-{$date}.log", implode("\n", [
        $line('10.0.0.2', '203.0.113.5', 'GET', 200, 5000, 'Mozilla/5.0 Firefox', '/'),
        $line('10.0.0.2', '198.51.100.1, 203.0.113.5', 'GET', 200, 3000, 'Mozilla/5.0 Firefox', '/about'),
        $line('10.0.0.2', '203.0.113.6', 'GET', 200, 900, 'Mozilla/5.0 Chrome', '/core/misc/drupal.js'),
        $line('127.0.0.1', '-', 'GET', 200, 100, 'curl/8.5', '/'),
        $line('10.0.0.2', '203.0.113.7', 'GET', 200, 200, 'Googlebot/2.1', '/'),
        $line('10.0.0.2', '203.0.113.8', 'POST', 303, 50, 'Mozilla/5.0 Safari', '/user/login'),
        $line('10.0.0.2', '203.0.113.9', 'GET', 404, 70, 'Mozilla/5.0 Safari', '/missing'),
    ]) . "\n");
    touch("{$dir}/traffic-2020-01-01.log");

    $process = new Process(['php', base_path('docker/drupal-runner/traffic/count.php'), $date], env: ['LIFNA_TRAFFIC_LOG_DIR' => $dir]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true))->toBe([
        'date' => $date,
        'requests' => 6,
        'page_views' => 2,
        'unique_visitors' => 1,
        'bandwidth_bytes' => 9220,
    ])->and(file_exists("{$dir}/traffic-2020-01-01.log"))->toBeFalse();

    array_map(unlink(...), glob("{$dir}/*") ?: []);
    rmdir($dir);
});

test('files are measured in the folder the site keeps Drupal in', function (): void {
    $site = siteWithoutCdn();
    $site->environments()->firstOrFail()->update(['drupal_docroot' => '/var/www/html/public_html']);
    $provisioner = originUsageProvisioner([], 5 * 1024 * 1024);
    app()->instance(SiteProvisioningService::class, $provisioner);

    app(UsageService::class)->collectUsage($site->fresh());

    expect($provisioner->calls)->toContain(['du', '-sb', '/var/www/html/public_html/sites/default/files'])
        ->not->toContain(['du', '-sb', '/var/www/html/web/sites/default/files']);
});
