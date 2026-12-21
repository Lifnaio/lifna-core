<?php

use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Server;
use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

function networkFakeDocker(string $psOutput = '', bool $networkExists = false): array
{
    $capture = storage_path('framework/testing/docker-calls-' . Str::random(8) . '.txt');
    $script = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($script));
    $escapedCapture = escapeshellarg($capture);
    $escapedPs = escapeshellarg($psOutput);
    $inspectExit = $networkExists ? 0 : 1;
    file_put_contents($script, <<<SH
#!/usr/bin/env sh
{ printf '%s\\037' "\$@"; printf '\\n'; } >> {$escapedCapture}
if [ "\$1" = "ps" ]; then printf '%s' {$escapedPs}; fi
case "\$1 \$2 \$3" in
  "network inspect lifna-"*-net) exit {$inspectExit} ;;
esac
exit 0
SH);
    chmod($script, 0755);
    config(['lifna.docker.binary' => $script, 'lifna.docker.network' => 'lifna-net']);

    return [$script, $capture];
}

/** @return list<string> */
function networkDockerCalls(string $capture): array
{
    if (! is_file($capture)) {
        return [];
    }

    return array_map(
        fn (string $line): string => implode(' ', array_filter(explode("\037", $line), fn (string $part): bool => $part !== '')),
        file($capture, FILE_IGNORE_NEW_LINES),
    );
}

test('isolating a site gives it its own network and moves its containers off the shared one', function (): void {
    [$script, $capture] = networkFakeDocker("lifna-acme-main\nlifna-acme-db\nlifna-acme-redis\n");
    $site = Site::factory()->create(['slug' => 'acme']);

    $result = (new RealSiteProvisioningService)->isolateSiteNetwork($site);
    $calls = networkDockerCalls($capture);

    expect($result['success'])->toBeTrue()
        ->and($calls)->toContain(
            "network create --label lifna.site=acme --label lifna.site_id={$site->id} lifna-acme-net",
            'network connect lifna-acme-net lifna-traefik',
            'network connect lifna-acme-net lifna-acme-db',
            'network disconnect lifna-net lifna-acme-main',
            'network disconnect lifna-net lifna-acme-redis',
        )
        ->and(collect($calls)->first(fn (string $call): bool => str_starts_with($call, 'ps')))->toBe('ps -a --filter label=lifna.site=acme --format {{.Names}}');

    $lastJoin = max(array_keys(array_filter($calls, fn (string $call): bool => str_starts_with($call, 'network connect'))));
    $firstLeave = min(array_keys(array_filter($calls, fn (string $call): bool => str_starts_with($call, 'network disconnect'))));
    expect($lastJoin)->toBeLessThan($firstLeave);

    @unlink($script);
    @unlink($capture);
});

test('an already isolated site keeps its network', function (): void {
    [$script, $capture] = networkFakeDocker('', networkExists: true);
    $site = Site::factory()->create(['slug' => 'acme']);

    $result = (new RealSiteProvisioningService)->isolateSiteNetwork($site);

    expect($result['success'])->toBeTrue()
        ->and(implode("\n", networkDockerCalls($capture)))->not->toContain('network create');

    @unlink($script);
    @unlink($capture);
});

test('workers and sidecars start on the site network with resource limits', function (): void {
    [$script, $capture] = networkFakeDocker();
    config(['lifna.docker.environment_memory' => '1g', 'lifna.docker.environment_pids' => 512]);
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);
    EnvironmentWorker::factory()->for($env)->create(['queues' => ['mail'], 'processes' => 1]);

    $provisioner = new RealSiteProvisioningService;
    $provisioner->syncWorkers($env);
    $provisioner->secureRedisSidecar($site);

    $runs = array_values(array_filter(networkDockerCalls($capture), fn (string $call): bool => str_starts_with($call, 'run ')));

    expect($runs)->toHaveCount(2)
        ->and($runs[0])->toContain('--network lifna-demo-net', '--security-opt no-new-privileges', '--pids-limit 512', '--memory 1g --memory-swap 1g')
        ->and($runs[0])->not->toContain('lifna-net ')
        ->and($runs[1])->toContain('--name lifna-demo-redis', '--network lifna-demo-net', '--security-opt no-new-privileges')
        ->and(networkDockerCalls($capture))->toContain('network connect lifna-demo-net lifna-traefik');

    @unlink($script);
    @unlink($capture);
});

test('a blank memory limit leaves memory uncapped but keeps the other limits', function (): void {
    [$script, $capture] = networkFakeDocker();
    config(['lifna.docker.environment_memory' => '']);
    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);
    EnvironmentWorker::factory()->for($env)->create(['queues' => ['mail'], 'processes' => 1]);

    (new RealSiteProvisioningService)->syncWorkers($env);
    $run = collect(networkDockerCalls($capture))->first(fn (string $call): bool => str_starts_with($call, 'run '));

    expect($run)->toContain('--pids-limit 2048', '--security-opt no-new-privileges')
        ->and($run)->not->toContain('--memory');

    @unlink($script);
    @unlink($capture);
});

test('deleting a site removes its network', function (): void {
    [$script, $capture] = networkFakeDocker();
    $site = Site::factory()->create(['slug' => 'acme']);

    (new RealSiteProvisioningService)->deleteSite($site);

    expect(networkDockerCalls($capture))->toContain('network disconnect -f lifna-acme-net lifna-traefik', 'network rm lifna-acme-net');

    @unlink($script);
    @unlink($capture);
});

test('the isolate command only touches sites with environments on this host', function (): void {
    [$script, $capture] = networkFakeDocker();
    $local = Site::factory()->create(['slug' => 'local-site']);
    Environment::factory()->for($local)->create(['slug' => 'main']);
    $podded = Site::factory()->create(['slug' => 'pod-site']);
    Environment::factory()->for($podded)->create(['slug' => 'main', 'server_id' => Server::factory()->create()->id]);

    $this->artisan('lifna:isolate-site-networks')->assertSuccessful();
    $calls = implode("\n", networkDockerCalls($capture));

    expect($calls)->toContain('lifna-local-site-net')
        ->and($calls)->not->toContain('lifna-pod-site-net');

    @unlink($script);
    @unlink($capture);
});
