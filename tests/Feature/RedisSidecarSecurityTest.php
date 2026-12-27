<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteSettingsGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * @param  array{pull?: bool, cached?: bool, run?: bool, ping?: bool}  $works
 */
function fakeRedisDocker(string $redisAuthLabel, string $envRunning = 'false', array $works = []): array
{
    $works += ['pull' => true, 'cached' => false, 'run' => true, 'ping' => true];
    $pull = $works['pull'] ? 'exit 0' : "echo 'registry-1.docker.io: TLS handshake timeout' >&2; exit 1";
    $cached = $works['cached'] ? 'exit 0' : "echo 'No such image' >&2; exit 1";
    $run = $works['run'] ? 'exit 0' : "echo 'exec: \"redis-server\": executable file not found' >&2; exit 125";
    $ping = $works['ping'] ? 'echo PONG; exit 0' : "echo 'NOAUTH Authentication required.'; exit 1";
    $log = storage_path('framework/testing/docker-log-' . Str::random(8) . '.txt');
    $bin = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($bin));
    $escapedLog = escapeshellarg($log);
    $authBranch = $redisAuthLabel === 'missing'
        ? 'exit 1'
        : 'printf ' . escapeshellarg($redisAuthLabel . "\n") . '; exit 0';
    file_put_contents($bin, <<<SH
#!/usr/bin/env sh
echo "\$*" >> {$escapedLog}
case "\$*" in
  *lifna.redis_auth*-redis) {$authBranch} ;;
  *State.Running*) printf '%s\n' {$envRunning}; exit 0 ;;
  pull*) {$pull} ;;
  "image inspect"*) {$cached} ;;
  "run -d --name "*-redis" "*) {$run} ;;
  exec*ping) [ -n "\$REDISCLI_AUTH" ] || exit 1; {$ping} ;;
esac
exit 0
SH);
    chmod($bin, 0755);
    config(['lifna.docker.binary' => $bin]);

    return [$bin, $log];
}

test('redis passwords are generated once and stored encrypted', function (): void {
    $site = Site::factory()->create(['redis_enabled' => true]);

    $password = $site->ensureRedisPassword();

    expect($password)->toHaveLength(48)
        ->and($site->fresh()->ensureRedisPassword())->toBe($password)
        ->and(DB::table('sites')->where('id', $site->id)->value('redis_password'))->not->toContain($password);
});

test('tenant settings carry the redis password when one is set', function (): void {
    $site = Site::factory()->create(['slug' => 'acme', 'redis_enabled' => true, 'email_use_platform_relay' => false]);
    $password = $site->ensureRedisPassword();
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain("\$settings['redis.connection']['password'] = '{$password}';");
});

test('tenant settings omit the password line for sites without one', function (): void {
    $site = Site::factory()->create(['redis_enabled' => true, 'email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($out)->toContain('redis.connection')
        ->and($out)->not->toContain("['redis.connection']['password']");
});

test('a new redis sidecar starts with a password', function (): void {
    [$bin, $log] = fakeRedisDocker('missing');
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);
    $calls = file_get_contents($log);
    $password = $site->fresh()->getRedisPasswordDecrypted();

    expect($result['success'])->toBeTrue()
        ->and($calls)->toContain('run -d --name lifna-demo-redis')
        ->and($calls)->toContain('--label lifna.redis_auth=1')
        ->and($calls)->toContain("redis-server --requirepass {$password}")
        ->and($calls)->not->toContain('rm -f lifna-demo-redis')
        ->and($result['output'])->not->toContain($password);

    @unlink($bin);
    @unlink($log);
});

test('a redis sidecar that already requires a password is left running', function (): void {
    [$bin, $log] = fakeRedisDocker('1');
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($log))->not->toContain('run -d');

    @unlink($bin);
    @unlink($log);
});

test('an unauthenticated redis sidecar is recreated with a password', function (): void {
    [$bin, $log] = fakeRedisDocker('');
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);
    Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);
    $calls = file_get_contents($log);

    expect($result['success'])->toBeTrue()
        ->and($calls)->toContain('rm -f lifna-demo-redis')
        ->and($calls)->toContain('--requirepass')
        ->and($calls)->toContain('lifna-demo-main')
        ->and($result['output'])->toContain('Recreated lifna-demo-redis');

    @unlink($bin);
    @unlink($log);
});

test('upgrading redis rewrites settings in running environments', function (): void {
    [$bin, $log] = fakeRedisDocker('', 'true');
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);
    Environment::factory()->for($site)->create(['slug' => 'main']);

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);

    expect($result['success'])->toBeTrue()
        ->and($result['output'])->toContain('Rewrote Redis settings for main');

    @unlink($bin);
    @unlink($log);
});

test('sites without redis are left alone', function (): void {
    [$bin, $log] = fakeRedisDocker('missing');
    $site = Site::factory()->create(['redis_enabled' => false]);

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);

    expect($result['success'])->toBeTrue()
        ->and(file_exists($log))->toBeFalse()
        ->and($site->fresh()->getRedisPasswordDecrypted())->toBeNull();

    @unlink($bin);
});

test('the secure-redis command sets passwords for redis sites only', function (): void {
    $redis = Site::factory()->create(['redis_enabled' => true]);
    $plain = Site::factory()->create(['redis_enabled' => false]);

    $this->artisan('lifna:secure-redis')->assertSuccessful();

    expect($redis->fresh()->getRedisPasswordDecrypted())->not->toBeNull()
        ->and($plain->fresh()->getRedisPasswordDecrypted())->toBeNull();
});

function redisServiceWithoutWaiting(): RealSiteProvisioningService
{
    return new class extends RealSiteProvisioningService
    {
        protected int $redisHealthAttempts = 2;

        protected int $redisHealthDelayMs = 0;
    };
}

test('the cache image is pulled before an old sidecar is touched and checked after it starts', function (): void {
    [$bin, $log] = fakeRedisDocker('');
    config(['lifna.redis.image' => 'valkey/valkey:9-alpine']);
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);
    $password = $site->ensureRedisPassword();

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);
    $calls = explode("\n", trim(file_get_contents($log)));
    $at = fn (string $prefix): int|false => collect($calls)->search(fn (string $c): bool => str_starts_with($c, $prefix));

    expect($result['success'])->toBeTrue()
        ->and($at('pull -q valkey/valkey:9-alpine'))->toBeLessThan($at('stop lifna-demo-redis'))
        ->and($at('rename lifna-demo-redis lifna-demo-redis--prev'))->toBeLessThan($at('run -d --name lifna-demo-redis'))
        ->and($at('exec -e REDISCLI_AUTH lifna-demo-redis redis-cli ping'))->toBeGreaterThan($at('run -d --name lifna-demo-redis'))
        ->and($at('rm -f lifna-demo-redis--prev'))->not->toBeFalse()
        ->and(implode("\n", $calls))->toContain('--pull=never')
        ->and(implode("\n", $calls))->toContain('--label lifna.redis_image=valkey/valkey:9-alpine')
        ->and(collect($calls)->first(fn (string $c): bool => str_starts_with($c, 'exec')))->not->toContain($password);

    @unlink($bin);
    @unlink($log);
});

test('a registry failure leaves the old cache sidecar untouched', function (): void {
    [$bin, $log] = fakeRedisDocker('', works: ['pull' => false]);
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);
    $calls = file_get_contents($log);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('was left as it is')
        ->and($calls)->not->toContain('stop lifna-demo-redis')
        ->and($calls)->not->toContain('rm -f lifna-demo-redis')
        ->and($calls)->not->toContain('run -d');

    @unlink($bin);
    @unlink($log);
});

test('a registry failure uses the copy of the cache image already on the host', function (): void {
    [$bin, $log] = fakeRedisDocker('missing', works: ['pull' => false, 'cached' => true]);
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);

    $result = (new RealSiteProvisioningService)->secureRedisSidecar($site);

    expect($result['success'])->toBeTrue()
        ->and(file_get_contents($log))->toContain('run -d --name lifna-demo-redis');

    @unlink($bin);
    @unlink($log);
});

test('a cache sidecar that fails to start is rolled back to the previous one', function (): void {
    [$bin, $log] = fakeRedisDocker('', works: ['run' => false]);
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);

    $result = redisServiceWithoutWaiting()->secureRedisSidecar($site);
    $calls = explode("\n", trim(file_get_contents($log)));
    $at = fn (string $prefix): int|false => collect($calls)->search(fn (string $c): bool => $c === $prefix);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('Restored the previous lifna-demo-redis')
        ->and($at('rename lifna-demo-redis--prev lifna-demo-redis'))->toBeGreaterThan($at('rm -f lifna-demo-redis'))
        ->and($at('start lifna-demo-redis'))->toBeGreaterThan($at('rename lifna-demo-redis--prev lifna-demo-redis'))
        ->and($calls)->not->toContain('exec -e REDISCLI_AUTH lifna-demo-redis redis-cli ping');

    @unlink($bin);
    @unlink($log);
});

test('a cache sidecar that does not answer its health check is rolled back', function (): void {
    [$bin, $log] = fakeRedisDocker('', works: ['ping' => false]);
    $site = Site::factory()->create(['slug' => 'demo', 'redis_enabled' => true]);

    $result = redisServiceWithoutWaiting()->secureRedisSidecar($site);
    $calls = file_get_contents($log);

    expect($result['success'])->toBeFalse()
        ->and($result['output'])->toContain('did not answer an authenticated PING')
        ->and($calls)->toContain('rename lifna-demo-redis--prev lifna-demo-redis')
        ->and(substr_count($calls, 'rm -f lifna-demo-redis--prev'))->toBe(1);

    @unlink($bin);
    @unlink($log);
});
