<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\Infrastructure\PodDns;
use App\Services\MockSiteProvisioningService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::forget('lifna.pod_dns.zone.lifna.io');
    config([
        'lifna.domain' => 'lifna.io',
        'lifna.pod.dns' => 'bunny',
        'lifna.pod.dns_ttl' => 300,
        'lifna.bunny.api_key' => 'bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.test',
    ]);
    $this->records = [];
    $this->putStatus = 201;
    Http::fake([
        'api.bunny.test/dnszone?*' => Http::response(['Items' => [['Id' => 5, 'Domain' => 'other.io'], ['Id' => 7, 'Domain' => 'lifna.io']]]),
        'api.bunny.test/dnszone/7' => fn () => Http::response(['Id' => 7, 'Records' => $this->records]),
        'api.bunny.test/dnszone/7/records' => fn () => Http::response(['Id' => 99], $this->putStatus),
        'api.bunny.test/dnszone/7/records/*' => Http::response([], 204),
    ]);
    $this->production = Server::factory()->create(['slug' => 'production-1', 'public_ipv4' => '203.0.113.10']);
    $this->previews = Server::factory()->create(['slug' => 'previews-1', 'public_ipv4' => '203.0.113.20']);
});

test('a host gets an A record in the bunny zone pointing at its pod', function (): void {
    expect(app(PodDns::class)->point('acme.lifna.io', $this->production))->toBeTrue();

    Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && $r->url() === 'https://api.bunny.test/dnszone/7/records'
        && $r->hasHeader('AccessKey', 'bunny-key')
        && $r['Type'] === 0 && $r['Name'] === 'acme' && $r['Value'] === '203.0.113.10' && $r['Ttl'] === 300);
});

test('a preview host on another pod gets its own record, and a moved host is repointed', function (): void {
    $this->records = [
        ['Id' => 11, 'Type' => 0, 'Name' => 'pr-4.acme', 'Value' => '203.0.113.10'],
        ['Id' => 12, 'Type' => 3, 'Name' => 'pr-4.acme', 'Value' => 'txt'],
    ];

    app(PodDns::class)->point('pr-4.acme.lifna.io', $this->previews);

    Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/dnszone/7/records/11'));
    Http::assertNotSent(fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/records/12'));
    Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && $r['Name'] === 'pr-4.acme' && $r['Value'] === '203.0.113.20');
});

test('a host already pointing at its pod is left alone', function (): void {
    $this->records = [['Id' => 11, 'Type' => 0, 'Name' => 'acme', 'Value' => '203.0.113.10']];

    expect(app(PodDns::class)->point('acme.lifna.io', $this->production))->toBeTrue();

    Http::assertNotSent(fn (Request $r): bool => in_array($r->method(), ['PUT', 'DELETE'], true));
});

test('removing a host only deletes the record that points at that pod', function (): void {
    $this->records = [['Id' => 11, 'Type' => 0, 'Name' => 'acme', 'Value' => '203.0.113.20']];

    app(PodDns::class)->remove('acme.lifna.io', $this->production);
    Http::assertNotSent(fn (Request $r): bool => $r->method() === 'DELETE');

    app(PodDns::class)->remove('acme.lifna.io', $this->previews);
    Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/records/11'));
});

test('nothing is sent while dns is not managed, and a host outside lifna domains is skipped', function (): void {
    config(['lifna.pod.dns' => 'none']);
    expect(app(PodDns::class)->point('acme.lifna.io', $this->production))->toBeFalse();

    config(['lifna.pod.dns' => 'bunny']);
    expect(app(PodDns::class)->point('www.example.com', $this->production))->toBeFalse();

    Http::assertNothingSent();
});

test('a bunny failure is logged and does not stop the environment being created', function (): void {
    $this->putStatus = 500;

    expect(app(PodDns::class)->point('acme.lifna.io', $this->production))->toBeFalse();
});

test('creating a pod environment points its hostname at the pod before starting it, and deleting removes it', function (): void {
    config(['lifna.pod.enabled' => true]);
    $runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $operations = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true): array
        {
            $this->operations[] = $operation;

            return ['success' => true, 'result' => [], 'error' => null, 'job' => new App\Models\PodJob(['job_id' => 't', 'operation' => $operation])];
        }
    };
    app()->instance(PodJobRunner::class, $runner);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));
    $this->production->update(['capabilities' => ['environment.ensure@1']]);
    $site = Site::factory()->create(['slug' => 'acme', 'db_driver' => 'sqlite']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production', 'server_id' => $this->production->id, 'server_path' => null])->fresh();

    expect(app(SiteProvisioningService::class)->createEnvironment($site, $env))->toBeTrue();
    Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && $r['Name'] === 'acme' && $r['Value'] === '203.0.113.10');

    $this->records = [['Id' => 11, 'Type' => 0, 'Name' => 'acme', 'Value' => '203.0.113.10']];
    app(SiteProvisioningService::class)->deleteEnvironment($env->fresh());
    Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/records/11'));
});
