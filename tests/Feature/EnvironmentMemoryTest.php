<?php

use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Services\EnvironmentMemoryService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerResizeService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\PodSiteProvisioningService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config(['lifna.pod.enabled' => true, 'lifna.pod.environment_memory' => '2g', 'lifna.hetzner.api_token' => 'token', 'lifna.hetzner.api_url' => 'https://api.hetzner.test/v1']);
    Sleep::fake();
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $calls = [];

        public array $refuse = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = [$operation, $params['container'] ?? null, $params['limits']['memory'] ?? null, $params['force'] ?? null];
            $ok = ! in_array($params['container'] ?? null, $this->refuse, true);

            return ['success' => $ok, 'result' => [], 'error' => $ok ? null : 'in use', 'job' => new PodJob(['job_id' => 'test'])];
        }
    };
    app()->instance(PodJobRunner::class, $this->runner);
    $this->server = Server::factory()->create([
        'provider' => 'hetzner', 'provider_server_id' => '7', 'provider_location' => 'fsn1', 'provider_server_type' => 'cx43',
        'capabilities' => ['environment.ensure@1', EnvironmentMemoryService::CAPABILITY], 'last_heartbeat_at' => now(),
        'capacity' => ['memory_bytes' => 15.4 * 1024 ** 3, 'disk_bytes' => 76 * 1024 ** 3],
    ]);
});

function hosted(string $slug, string $type = 'production', array $attributes = []): Environment
{
    $site = Site::where('slug', $slug)->first() ?? Site::factory()->create(['slug' => $slug, 'db_driver' => 'sqlite', 'redis_enabled' => false]);

    return Environment::factory()->for($site)->create(['slug' => $type === 'production' ? 'main' : 'staging', 'type' => $type, 'server_id' => test()->server->id, ...$attributes])->fresh();
}

function capsSet(): array
{
    return array_map(fn (array $call): string => "{$call[1]} {$call[2]}", array_values(array_filter(test()->runner->calls, fn (array $call): bool => $call[0] === 'environment.limits')));
}

test('one busy site gets the server\'s spare memory, and its test copy keeps the standard cap', function (): void {
    $live = hosted('acme');
    $staging = hosted('acme', 'development');

    $this->artisan('lifna:sync-environment-memory')->assertSuccessful();

    // 15,769 MB, less 1,024 for the system, 768 for the database and 2,048 for the test copy, in steps of 256.
    expect(capsSet())->toBe(['lifna-acme-main 11776m'])
        ->and($live->fresh()->memory_cap_mb)->toBe(11776)
        ->and($staging->fresh()->memory_cap_mb)->toBeNull();

    $this->artisan('lifna:sync-environment-memory');
    expect(capsSet())->toHaveCount(1);
});

test('raised caps never add up to more than the server has', function (int $live, int $tests, int $raisedSites): void {
    foreach (range(1, $live) as $i) {
        hosted("shop-{$i}");
    }
    for ($i = 1; $i <= $tests; $i++) {
        hosted("shop-{$i}", 'development');
    }
    app(EnvironmentMemoryService::class)->sync($this->server);

    $raised = Environment::whereNotNull('memory_cap_mb')->get();
    $total = 1024 + $live * 768 + Environment::all()->sum(fn (Environment $env): int => $env->memory_cap_mb ?? 2048);
    expect($raised->isEmpty() || $total <= 15.4 * 1024)->toBeTrue()
        ->and($raised->count())->toBe($raisedSites);
})->with([[1, 0, 1], [2, 1, 2], [2, 2, 2], [4, 0, 4], [6, 0, 0], [5, 5, 0]]);

test('a new site makes the others give memory back before it starts', function (): void {
    hosted('acme', attributes: ['memory_cap_mb' => 13824]);
    $joining = hosted('atlas');

    app(PodSiteProvisioningService::class)->createEnvironment($joining->site, $joining);

    $first = $this->runner->calls[0];
    $ensure = collect($this->runner->calls)->firstWhere(0, 'environment.ensure');
    expect($first)->toBe(['environment.limits', 'lifna-acme-main', '6400m', false])
        ->and($ensure[2])->toBe('6400m')
        ->and($joining->fresh()->memory_cap_mb)->toBe(6400);
});

test('nothing is raised when another site can\'t give its memory back yet', function (): void {
    $big = hosted('acme', attributes: ['memory_cap_mb' => 13824]);
    $other = hosted('atlas');
    $this->runner->refuse = ['lifna-acme-main'];

    app(EnvironmentMemoryService::class)->sync($this->server);

    expect($big->fresh()->memory_cap_mb)->toBe(13824)->and($other->fresh()->memory_cap_mb)->toBeNull()->and(capsSet())->toHaveCount(1);
});

test('caps wait for a pod that can lower them and for the size it really has', function (array $attributes): void {
    hosted('acme');
    $this->server->update($attributes);

    app(EnvironmentMemoryService::class)->sync($this->server->fresh());
    expect($this->runner->calls)->toBe([])->and(app(EnvironmentMemoryService::class)->raisedCapFor(Environment::first(), $this->server->fresh()))->toBeNull();
})->with([
    'older agent' => [['capabilities' => ['environment.ensure@1']]],
    'being resized' => [['resizing_to' => 'cx33']],
    'no heartbeat since the resize' => [['last_resized_at' => '2099-01-01 00:00:00']],
    'offline' => [['status' => 'offline']],
]);

function resizeTo(string $type): void
{
    test()->partialMock(ServerCatalogue::class, fn ($mock) => $mock->shouldReceive('options')->andReturn(['regions' => [], 'sizes' => array_map(fn (array $s): array => [
        'name' => $s[0], 'label' => $s[0], 'family' => 'Shared vCPU', 'cores' => $s[1], 'memory_gb' => (float) $s[1] * 2, 'disk_gb' => 80, 'price_pence' => ['fsn1' => $s[1] * 100], 'provider_cost' => [],
    ], [['cx33', 4], ['cx43', 8]])]));
    Http::fake([
        'api.hetzner.test/v1/servers/7/actions/*' => Http::response(['action' => ['id' => 1, 'status' => 'success']], 201),
        'api.hetzner.test/v1/servers/7' => Http::response(['server' => ['status' => 'off']]),
    ]);
    app(ServerResizeService::class)->request(test()->server, $type);
}

test('caps come down to fit the smaller size before the server does', function (): void {
    $live = hosted('acme', attributes: ['memory_cap_mb' => 13824]);

    resizeTo('cx33');

    // 8 GB leaves 7,700 MB usable, less 1,024 and 768.
    expect($this->runner->calls)->toBe([['environment.limits', 'lifna-acme-main', '5888m', true]])
        ->and($live->fresh()->memory_cap_mb)->toBe(5888)
        ->and($this->server->fresh()->provider_server_type)->toBe('cx33');
});

test('the server isn\'t touched when a cap can\'t come down first', function (): void {
    hosted('acme', attributes: ['memory_cap_mb' => 13824]);
    $this->runner->refuse = ['lifna-acme-main'];

    resizeTo('cx33');

    expect($this->server->fresh()->provider_server_type)->toBe('cx43')
        ->and($this->server->fresh()->resize_error)->toContain('couldn\'t lower how much memory');
    Http::assertNothingSent();
});
