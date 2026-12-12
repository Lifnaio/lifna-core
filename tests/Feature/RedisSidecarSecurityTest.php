<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteSettingsGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

function fakeRedisDocker(string $redisAuthLabel, string $envRunning = 'false'): array
{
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
