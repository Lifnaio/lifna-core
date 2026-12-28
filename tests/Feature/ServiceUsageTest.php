<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\ServiceUsageHour;
use App\Models\Site;
use App\Models\User;
use App\Services\PodEnrolmentService;
use App\Services\PodRequestVerifier;
use App\Services\ServiceUsageService;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 20)->setTime(12, 2));
    $this->server = Server::factory()->create(['capacity' => ['cpu_cores' => 4]]);
    $this->user = User::factory()->create();
    $this->site = Site::factory()->for($this->user)->create(['slug' => 'fern-mill', 'name' => 'Fern Mill']);
    $this->main = Environment::factory()->for($this->site)->create(['slug' => 'main', 'type' => 'production', 'server_id' => $this->server->id]);
});

function serviceReading(string $container, float $cpu, int $mb, int $limitMb = 0): array
{
    return ['container' => $container, 'cpu_percent' => $cpu, 'memory_bytes' => $mb * 1024 ** 2, 'memory_limit_bytes' => $limitMb * 1024 ** 2];
}

test('readings add up per container and hour, as a share of the whole server', function (): void {
    $usage = app(ServiceUsageService::class);
    $usage->record($this->server, [serviceReading('lifna-fern-mill-main', 40, 200, 1024), serviceReading('lifna-fern-mill-db', 8, 300), serviceReading('lifna-fern-mill-redis', 1, 20)]);
    $this->travel(5)->minutes();
    $usage->record($this->server, [serviceReading('lifna-fern-mill-main', 80, 400, 1024)]);

    expect(ServiceUsageHour::count())->toBe(3);
    $web = ServiceUsageHour::where('service', 'web')->sole();
    expect($web->samples)->toBe(2)
        ->and($web->cpu_total)->toBe(30.0)
        ->and($web->cpu_max)->toBe(20.0)
        ->and($web->memory_max)->toBe(400 * 1024 ** 2)
        ->and($web->environment_id)->toBe($this->main->id);
    expect(ServiceUsageHour::where('service', 'database')->sole()->environment_id)->toBeNull();

    $report = $usage->report($this->site, '24h');
    expect($report)->toHaveCount(1)
        ->and(array_column($report[0]['rows'], 'service'))->toBe(['web', 'database', 'cache'])
        ->and($report[0]['rows'][0]['cpu_average'])->toBe(15.0)
        ->and($report[0]['labels'])->toHaveCount(24)
        ->and($report[0]['series'][0]['cpu'][22])->toBeNull()
        ->and($report[0]['series'][0]['cpu'][23])->toBe(15.0);
});

test('a server cannot report on a site it does not host', function (): void {
    app(ServiceUsageService::class)->record(Server::factory()->create(), [serviceReading('lifna-fern-mill-main', 40, 200)]);

    expect(ServiceUsageHour::count())->toBe(0);
});

test('unknown containers and broken readings are skipped without losing the rest', function (): void {
    app(ServiceUsageService::class)->record($this->server, [
        'nonsense', ['container' => ['x']], ['container' => 'lifna-fern-mill-db'], serviceReading('lifna-router', 5, 50),
        serviceReading('lifna-fern-mill-main--next-abc', 5, 50), serviceReading('lifna-fern-mill-main', 9000, 200),
    ]);

    expect(ServiceUsageHour::sole()->cpu_last)->toBe(100.0);
});

test('a signed heartbeat stores its services, and one with odd rows still counts as a check-in', function (): void {
    config(['lifna.pod.enabled' => true]);
    $pair = sodium_crypto_sign_keypair();
    $enrolment = app(PodEnrolmentService::class);
    $pod = $enrolment->register('Pod One');
    $report = ['pod_version' => '0.4.0', 'capabilities' => [], 'capacity' => [
        'cpu_cores' => 2, 'load_1m' => 0.4, 'memory_bytes' => 8_000_000_000, 'memory_used_bytes' => 2_000_000_000,
        'disk_bytes' => 160_000_000_000, 'disk_used_bytes' => 40_000_000_000, 'containers' => 3,
    ]];
    $enrolment->enrol($enrolment->issueToken($pod), $report + ['public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'protocol_versions' => ['1.0']]);
    $this->main->update(['server_id' => $pod->id]);

    $body = (string) json_encode($report + ['services' => [serviceReading('lifna-fern-mill-main', 50, 200), 'odd']]);
    $timestamp = (string) now()->getTimestamp();
    $nonce = Str::random(32);
    $signature = sodium_crypto_sign_detached(PodRequestVerifier::canonical('POST', '/api/pod/v1/heartbeat', $timestamp, $nonce, $body), sodium_crypto_sign_secretkey($pair));
    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_LIFNA_POD' => (string) $pod->id,
        'HTTP_X_LIFNA_TIMESTAMP' => $timestamp, 'HTTP_X_LIFNA_NONCE' => $nonce, 'HTTP_X_LIFNA_SIGNATURE' => base64_encode($signature),
    ], $body)->assertOk();

    expect(ServiceUsageHour::sole()->cpu_last)->toBe(25.0);
});

test('the usage page lists each service with its CPU and memory', function (): void {
    app(ServiceUsageService::class)->record($this->server, [
        serviceReading('lifna-fern-mill-main', 40, 200, 1024), serviceReading('lifna-fern-mill-db', 8, 300), serviceReading('lifna-fern-mill-redis', 0.1, 20),
    ]);

    $this->actingAs($this->user)->get(route('sites.usage', $this->site->slug))
        ->assertOk()
        ->assertSeeInOrder(['Web server', 'Production', '10.0%', '200 MB', 'of 1.0 GB', 'MariaDB', '2.0%', '300 MB', 'Valkey', '20.0 MB'])
        ->assertSee('data-usage-chart="service-memory"', false)
        ->assertSee('data-usage-chart="service-cpu"', false)
        ->assertDontSee($this->server->name);

    $this->travel(1)->hours();
    $this->get(route('sites.usage', [$this->site->slug, 'services' => '7d']))->assertOk()->assertSee('No reading');
});

test('another team cannot see a site\'s services, and a site with no readings says so', function (): void {
    $this->actingAs($this->user)->get(route('sites.usage', $this->site->slug))->assertOk()->assertSee('No readings yet');
    $this->actingAs(User::factory()->create())->get(route('sites.usage', $this->site->slug))->assertForbidden();
});

test('a site on two servers keeps them apart, Production first, and leaves out deleted environments', function (): void {
    $other = Server::factory()->create(['capacity' => ['cpu_cores' => 2]]);
    $staging = Environment::factory()->for($this->site)->create(['slug' => 'staging', 'type' => 'development', 'server_id' => $other->id]);
    $usage = app(ServiceUsageService::class);
    $usage->record($other, [serviceReading('lifna-fern-mill-staging', 10, 100), serviceReading('lifna-fern-mill-db', 10, 100)]);
    $usage->record($this->server, [serviceReading('lifna-fern-mill-main', 10, 100)]);

    $report = $usage->report($this->site, '24h');
    expect(array_map(fn (array $group): int => $group['server']->id, $report))->toBe([$this->server->id, $other->id])
        ->and($report[1]['rows'])->toHaveCount(2);

    $staging->delete();
    expect($usage->report($this->site->fresh(), '24h')[1]['rows'])->toHaveCount(1);
});

test('old hours are pruned', function (): void {
    app(ServiceUsageService::class)->record($this->server, [serviceReading('lifna-fern-mill-main', 10, 100)]);
    $this->travel(31)->days();

    expect((new ServiceUsageHour)->prunable()->count())->toBe(1);
});
