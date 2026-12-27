<?php

use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RealSiteProvisioningService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteAddonService;
use App\Services\SiteProvisioningService;
use App\Services\SiteSettingsGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

function fakeRabbitmqDocker(string $imageLabel): array
{
    $log = storage_path('framework/testing/docker-log-' . Str::random(8) . '.txt');
    $bin = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($bin));
    $escapedLog = escapeshellarg($log);
    $labelBranch = $imageLabel === 'missing'
        ? 'exit 1'
        : 'printf ' . escapeshellarg($imageLabel . "\n") . '; exit 0';
    file_put_contents($bin, <<<SH
#!/usr/bin/env sh
echo "\$*" >> {$escapedLog}
case "\$*" in
  inspect*lifna.rabbitmq_image*) {$labelBranch} ;;
esac
exit 0
SH);
    chmod($bin, 0755);
    config(['lifna.docker.binary' => $bin, 'lifna.rabbitmq.image' => 'rabbitmq:4.4-alpine', 'lifna.rabbitmq.memory' => '512m']);

    return [$bin, $log];
}

test('rabbitmq is off by default', function (): void {
    $site = Site::factory()->create();

    expect($site->fresh()->rabbitmq_enabled)->toBeFalse();
});

test('each environment gets its own rabbitmq password, stored encrypted', function (): void {
    $site = Site::factory()->create(['rabbitmq_enabled' => true]);
    $main = Environment::factory()->for($site)->create(['slug' => 'main']);
    $dev = Environment::factory()->for($site)->create(['slug' => 'dev']);

    $password = $main->ensureRabbitmqPassword();

    expect(strlen((string) $password))->toBeGreaterThanOrEqual(16)
        ->and($password)->toMatch('/^[0-9a-f]+$/')
        ->and($main->fresh()->ensureRabbitmqPassword())->toBe($password)
        ->and($dev->ensureRabbitmqPassword())->not->toBe($password)
        ->and(DB::table('environments')->where('id', $main->id)->value('rabbitmq_password'))->not->toContain($password);
});

test('the runtime spec gives drupal the rabbitmq connection only when enabled', function (): void {
    $site = Site::factory()->create(['slug' => 'acme']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $off = (new RealSiteProvisioningService)->runtimeSpec($site, $env);
    expect($off['env']['LIFNA_RABBITMQ_ENABLED'])->toBe('0')
        ->and($off['env'])->not->toHaveKey('RABBITMQ_URL')
        ->and($env->fresh()->getRabbitmqPasswordDecrypted())->toBeNull();

    $site->update(['rabbitmq_enabled' => true]);
    $on = (new RealSiteProvisioningService)->runtimeSpec($site, $env);
    $password = $env->fresh()->getRabbitmqPasswordDecrypted();

    expect($on['env']['LIFNA_RABBITMQ_ENABLED'])->toBe('1')
        ->and($on['env']['RABBITMQ_HOST'])->toBe('lifna-acme-main-rabbitmq')
        ->and($on['env']['RABBITMQ_PORT'])->toBe('5672')
        ->and($on['env']['RABBITMQ_USER'])->toBe('lifna')
        ->and($on['env']['RABBITMQ_PASSWORD'])->toBe($password)
        ->and($on['env']['RABBITMQ_VHOST'])->toBe('/')
        ->and($on['env']['RABBITMQ_URL'])->toBe("amqp://lifna:{$password}@lifna-acme-main-rabbitmq:5672/%2F");
});

test('a site can point drupal at its own rabbitmq with env vars', function (): void {
    $site = Site::factory()->create(['rabbitmq_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['env_vars' => ['RABBITMQ_HOST' => 'goose.rmq.cloudamqp.com']]);

    $spec = (new RealSiteProvisioningService)->runtimeSpec($site, $env);

    expect($spec['env']['RABBITMQ_HOST'])->toBe('goose.rmq.cloudamqp.com');
});

test('tenant settings fill the rabbitmq module credentials from the env vars', function (): void {
    $site = Site::factory()->create(['rabbitmq_enabled' => true, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->for($site)->create();

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("'host' => getenv('RABBITMQ_HOST'),")
        ->and($out)->toContain("'password' => getenv('RABBITMQ_PASSWORD'),")
        ->and($out)->toContain("\$settings['bunny_credentials']['default'] ??= \$lifna_rabbitmq;")
        ->and($out)->toContain("\$settings['rabbitmq_credentials']['default'] ??= \$lifna_rabbitmq;")
        ->and($out)->not->toContain('queue_default');

    $site->update(['rabbitmq_enabled' => false]);
    expect((new SiteSettingsGenerator)->generate($env->fresh()->load('site')))->not->toContain('bunny_credentials');
});

test('the generated rabbitmq settings are valid php that keeps credentials a project already set', function (): void {
    $site = Site::factory()->create(['rabbitmq_enabled' => true, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->for($site)->create();
    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    $block = Str::between($out, '// --- RabbitMQ (managed by Lifna) ---', "\n\n\n");

    putenv('RABBITMQ_HOST=lifna-x-main-rabbitmq');
    putenv('RABBITMQ_PASSWORD=secret');
    $settings = ['rabbitmq_credentials' => ['default' => ['host' => 'mine']]];
    eval($block);
    putenv('RABBITMQ_HOST');
    putenv('RABBITMQ_PASSWORD');

    expect($settings['bunny_credentials']['default'])->toMatchArray(['host' => 'lifna-x-main-rabbitmq', 'port' => 5672, 'vhost' => '/', 'password' => 'secret'])
        ->and($settings['rabbitmq_credentials']['default'])->toBe(['host' => 'mine']);
});

test('a new rabbitmq sidecar is private, memory-limited and keeps its data under a fixed hostname', function (): void {
    [$bin, $log] = fakeRabbitmqDocker('missing');
    $site = Site::factory()->create(['slug' => 'demo', 'rabbitmq_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->ensureRabbitmqSidecar($site, $env);
    $calls = file_get_contents($log);
    $password = $env->fresh()->getRabbitmqPasswordDecrypted();

    expect($result['success'])->toBeTrue()
        ->and($calls)->toContain("volume inspect lifna-demo-main-{$site->id}-rabbitmq-data")
        ->and($calls)->toContain('run -d --name lifna-demo-main-rabbitmq --hostname rabbitmq')
        ->and($calls)->toContain('--memory 512m')
        ->and($calls)->toContain("-v lifna-demo-main-{$site->id}-rabbitmq-data:/var/lib/rabbitmq")
        ->and($calls)->toContain('RABBITMQ_DEFAULT_USER=lifna')
        ->and($calls)->toContain("RABBITMQ_DEFAULT_PASS={$password}")
        ->and($calls)->toContain('RABBITMQ_SERVER_ADDITIONAL_ERL_ARGS=-rabbit total_memory_available_override_value 536870912')
        ->and($calls)->toContain('rabbitmq:4.4-alpine')
        ->and($calls)->not->toContain(' -p ')
        ->and($calls)->not->toContain('--publish');

    @unlink($bin);
    @unlink($log);
});

test('a rabbitmq sidecar on the configured image is only started', function (): void {
    [$bin, $log] = fakeRabbitmqDocker('rabbitmq:4.4-alpine');
    $site = Site::factory()->create(['slug' => 'demo', 'rabbitmq_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    (new RealSiteProvisioningService)->ensureRabbitmqSidecar($site, $env);
    $calls = file_get_contents($log);

    expect($calls)->toContain('start lifna-demo-main-rabbitmq')
        ->and($calls)->not->toContain('run -d');

    @unlink($bin);
    @unlink($log);
});

test('a rabbitmq sidecar on another image is recreated on the same volume', function (): void {
    [$bin, $log] = fakeRabbitmqDocker('rabbitmq:4.3-alpine');
    $site = Site::factory()->create(['slug' => 'demo', 'rabbitmq_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    (new RealSiteProvisioningService)->ensureRabbitmqSidecar($site, $env);
    $calls = file_get_contents($log);

    expect($calls)->toContain('rm -f lifna-demo-main-rabbitmq')
        ->and($calls)->toContain('run -d --name lifna-demo-main-rabbitmq')
        ->and($calls)->not->toContain('volume rm');

    @unlink($bin);
    @unlink($log);
});

test('deleting an environment removes its rabbitmq and queued messages', function (): void {
    [$bin, $log] = fakeRabbitmqDocker('missing');
    $site = Site::factory()->create(['slug' => 'demo', 'rabbitmq_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    (new RealSiteProvisioningService)->deleteEnvironment($env);
    $calls = file_get_contents($log);

    expect($calls)->toContain('rm -f lifna-demo-main-rabbitmq')
        ->and($calls)->toContain("volume rm -f lifna-demo-main-{$site->id}-rabbitmq-data");

    @unlink($bin);
    @unlink($log);
});

test('docker memory limits convert to bytes', function (): void {
    expect(RealSiteProvisioningService::memoryBytes('512m'))->toBe(536870912)
        ->and(RealSiteProvisioningService::memoryBytes('1g'))->toBe(1073741824)
        ->and(RealSiteProvisioningService::memoryBytes('2048k'))->toBe(2097152)
        ->and(fn (): int => RealSiteProvisioningService::memoryBytes('lots'))->toThrow(InvalidArgumentException::class);
});

test('owners on a paid plan can turn rabbitmq on in site add-ons', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active']);

    $this->actingAs($owner)
        ->post(route('sites.addons', $site->slug), ['redis_enabled' => '0', 'meilisearch_enabled' => '0', 'rabbitmq_enabled' => '1'])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($site->fresh()->rabbitmq_enabled)->toBeTrue();

    $this->actingAs($owner)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('name="rabbitmq_enabled"', false)
        ->assertSee('RABBITMQ_URL')
        ->assertSee('#use-rabbitmq', false)
        ->assertDontSee('Available on paid plans');
});

test('free sites cannot turn rabbitmq on', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'free']);

    $this->actingAs($owner)
        ->post(route('sites.addons', $site->slug), ['rabbitmq_enabled' => '1'])
        ->assertSessionHasErrors('rabbitmq_enabled');

    expect($site->fresh()->rabbitmq_enabled)->toBeFalse();
});

test('free sites can still turn rabbitmq off', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'free', 'rabbitmq_enabled' => true]);

    $this->actingAs($owner)
        ->post(route('sites.addons', $site->slug), ['redis_enabled' => '1', 'rabbitmq_enabled' => '0'])
        ->assertSessionHasNoErrors();

    expect($site->fresh()->rabbitmq_enabled)->toBeFalse()
        ->and($site->fresh()->redis_enabled)->toBeTrue();
});

test('other users cannot turn rabbitmq on', function (): void {
    $site = Site::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('sites.addons', $site->slug), ['rabbitmq_enabled' => '1']);

    expect($site->fresh()->rabbitmq_enabled)->toBeFalse();
});

test('rabbitmq billing syncs a single stripe item that follows the toggle', function (): void {
    config(['lifna.rabbitmq.stripe_price_id' => 'price_rabbit']);
    $calls = [];
    $subscription = Mockery::mock();
    $subscription->shouldReceive('hasPrice')->with('price_rabbit')->andReturn(false, true);
    $subscription->shouldReceive('addPrice')->once()->with('price_rabbit', 1)->andReturnUsing(function () use (&$calls): void {
        $calls[] = 'add';
    });
    $subscription->shouldReceive('removePrice')->once()->with('price_rabbit')->andReturnUsing(function () use (&$calls): void {
        $calls[] = 'remove';
    });
    $user = Mockery::mock(User::class)->makePartial();
    $user->shouldReceive('subscribed')->with('default')->andReturn(true);
    $user->shouldReceive('subscription')->with('default')->andReturn($subscription);
    $site = Mockery::mock(Site::class)->makePartial();
    $site->shouldReceive('fresh')->andReturnSelf();
    $site->shouldReceive('isBillingExempt')->andReturn(false);
    $site->setRelation('user', $user);

    $site->rabbitmq_enabled = true;
    expect(app(SiteAddonService::class)->syncRabbitmq($site))->toBeTrue();
    $site->rabbitmq_enabled = false;
    expect(app(SiteAddonService::class)->syncRabbitmq($site))->toBeTrue()
        ->and($calls)->toBe(['add', 'remove']);
});

test('pods get the rabbitmq sidecar spec, or a request to remove it', function (): void {
    config(['lifna.pod.enabled' => true, 'lifna.rabbitmq.image' => 'rabbitmq:4.4-alpine', 'lifna.rabbitmq.memory' => '512m']);
    $runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $calls = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = ['operation' => $operation, 'params' => $params];

            return ['success' => true, 'result' => ['docroot' => '/var/www/html/web'], 'error' => null, 'job' => new PodJob(['job_id' => 'test', 'operation' => $operation])];
        }
    };
    app()->instance(PodJobRunner::class, $runner);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));
    $pod = Server::factory()->create(['slug' => 'pod-1']);
    $site = Site::factory()->create(['slug' => 'acme', 'db_driver' => 'sqlite', 'rabbitmq_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'server_id' => $pod->id, 'server_path' => null])->fresh();

    app(SiteProvisioningService::class)->createEnvironment($site, $env);
    $params = $runner->calls[0]['params'];
    $password = $env->fresh()->getRabbitmqPasswordDecrypted();

    expect($params['rabbitmq']['enabled'])->toBeTrue()
        ->and($params['rabbitmq']['container'])->toBe('lifna-acme-main-rabbitmq')
        ->and($params['rabbitmq']['volume'])->toBe("lifna-acme-main-{$site->id}-rabbitmq-data")
        ->and($params['rabbitmq']['image'])->toBe('rabbitmq:4.4-alpine')
        ->and($params['rabbitmq']['memory'])->toBe('512m')
        ->and($params['rabbitmq']['env'])->toBe([
            'RABBITMQ_DEFAULT_USER' => 'lifna',
            'RABBITMQ_DEFAULT_PASS' => $password,
            'RABBITMQ_SERVER_ADDITIONAL_ERL_ARGS' => '-rabbit total_memory_available_override_value 536870912',
        ])
        ->and($params['env']['RABBITMQ_HOST'])->toBe('lifna-acme-main-rabbitmq');

    $site->update(['rabbitmq_enabled' => false]);
    app(SiteProvisioningService::class)->createEnvironment($site->fresh(), $env->fresh());
    $off = $runner->calls[1]['params']['rabbitmq'];

    expect($off)->toBe(['enabled' => false, 'container' => 'lifna-acme-main-rabbitmq', 'volume' => "lifna-acme-main-{$site->id}-rabbitmq-data"]);
});
