<?php

use App\Models\PodJob;
use App\Models\Server;
use App\Models\User;
use App\Services\PodAgentUpgradeService;
use App\Services\PodEnrolmentService;
use App\Services\PodJobSigner;
use App\Services\PodRequestVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

const UPGRADE_AMD64 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const UPGRADE_ARM64 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

beforeEach(function (): void {
    $pair = PodJobSigner::generateKeyPair();
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.job_signing_key' => $pair['secret'],
        'lifna.pod.agent_version' => 'v0.3.0',
        'lifna.pod.agent_release_url' => 'https://releases.test/lifna-pod/releases',
        'lifna.pod.auto_upgrade' => true,
    ]);
    Cache::flush();
    Http::fake([
        'releases.test/lifna-pod/releases/download/v0.3.0/checksums.txt' => Http::response(UPGRADE_AMD64 . "  lifna-pod_linux_amd64\n" . UPGRADE_ARM64 . "  lifna-pod_linux_arm64\n"),
        'releases.test/lifna-pod/releases/latest' => Http::response('', 302, ['Location' => 'https://releases.test/lifna-pod/releases/tag/v0.4.1']),
        '*' => Http::response('', 404),
    ]);
});

function upgradablePod(string $version = '0.2.1', bool $canUpgrade = true): array
{
    $pair = sodium_crypto_sign_keypair();
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Pod ' . Str::random(4));
    $service->enrol($service->issueToken($server), [
        'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        'pod_version' => $version,
        'protocol_versions' => ['1.0'],
        'capabilities' => $canUpgrade ? ['pod.reconcile@1', 'agent.upgrade@1'] : ['pod.reconcile@1'],
        'capacity' => ['cpu_cores' => 2, 'load_1m' => 0, 'memory_bytes' => 1, 'memory_used_bytes' => 0, 'disk_bytes' => 1, 'disk_used_bytes' => 0, 'containers' => 0],
    ]);

    return [$server->fresh(), sodium_crypto_sign_secretkey($pair)];
}

function upgradeHeartbeat($test, Server $server, string $secret, array $extra)
{
    $body = json_encode(array_merge([
        'pod_version' => $server->pod_version,
        'capabilities' => $server->capabilities,
        'capacity' => ['cpu_cores' => 2, 'load_1m' => 0, 'memory_bytes' => 1, 'memory_used_bytes' => 0, 'disk_bytes' => 1, 'disk_used_bytes' => 0, 'containers' => 0],
    ], $extra));
    $ts = (string) now()->getTimestamp();
    $nonce = Str::random(32);
    $uri = '/api/pod/v1/heartbeat';
    $sig = sodium_crypto_sign_detached(PodRequestVerifier::canonical('POST', $uri, $ts, $nonce, $body), $secret);

    return $test->call('POST', $uri, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LIFNA_POD' => (string) $server->id, 'HTTP_X_LIFNA_TIMESTAMP' => $ts,
        'HTTP_X_LIFNA_NONCE' => $nonce, 'HTTP_X_LIFNA_SIGNATURE' => base64_encode($sig),
    ], $body);
}

test('pods on an older agent get a signed upgrade job with the release checksums', function (): void {
    [$server] = upgradablePod('0.2.1');

    $this->artisan('lifna:upgrade-pod-agents')->assertSuccessful();

    $job = PodJob::where('server_id', $server->id)->sole();
    expect($job->operation)->toBe('agent.upgrade')
        ->and($job->params['version'])->toBe('v0.3.0')
        ->and($job->params['url'])->toBe('https://releases.test/lifna-pod/releases/download/v0.3.0')
        ->and($job->params['sha256'])->toBe(['amd64' => UPGRADE_AMD64, 'arm64' => UPGRADE_ARM64]);

    $this->artisan('lifna:upgrade-pod-agents')->assertSuccessful();
    expect(PodJob::where('server_id', $server->id)->count())->toBe(1);
});

test('pods already on the release, newer, or running a dev build are left alone', function (): void {
    upgradablePod('0.3.0');
    upgradablePod('v0.3.0');
    upgradablePod('0.4.0');
    upgradablePod('0.1.0-dev');

    $this->artisan('lifna:upgrade-pod-agents')->assertSuccessful();

    expect(PodJob::count())->toBe(0);
});

test('pods whose agent predates automatic upgrades are skipped and flagged for re-enrolment', function (): void {
    [$server] = upgradablePod('0.2.1', canUpgrade: false);

    $result = app(PodAgentUpgradeService::class)->dispatchDue();

    expect(PodJob::count())->toBe(0)
        ->and($result['skipped'][$server->slug])->toContain('Re-enrol');
});

test('latest resolves to the newest release tag', function (): void {
    config(['lifna.pod.agent_version' => 'latest']);

    expect(app(PodAgentUpgradeService::class)->targetVersion())->toBe('v0.4.1');
});

test('a pin older than the minimum agent is raised to it, with a warning', function (): void {
    config(['lifna.pod.agent_version' => 'v0.2.2', 'lifna.pod.agent_minimum_version' => 'v0.3.0']);
    [$server] = upgradablePod('0.2.2');

    $this->artisan('lifna:upgrade-pod-agents', ['--server' => $server->slug])
        ->expectsOutputToContain('LIFNA_POD_AGENT_VERSION is v0.2.2, older than v0.3.0')
        ->expectsOutputToContain("{$server->slug}: upgrade to v0.3.0 queued.")
        ->assertSuccessful();

    expect(PodJob::where('server_id', $server->id)->sole()->params['version'])->toBe('v0.3.0');
});

test('the minimum agent does not hold back a newer target', function (): void {
    config(['lifna.pod.agent_minimum_version' => 'v0.3.3']);
    $upgrades = app(PodAgentUpgradeService::class);

    config(['lifna.pod.agent_version' => 'latest']);
    expect($upgrades->targetVersion())->toBe('v0.4.1')->and($upgrades->pinWarning())->toBeNull();

    config(['lifna.pod.agent_version' => 'v0.3.4']);
    expect($upgrades->targetVersion())->toBe('v0.3.4')->and($upgrades->pinWarning())->toBeNull();
});

test('naming a pod that is not due an upgrade says why instead of claiming every pod is current', function (): void {
    [$current] = upgradablePod('0.3.0');
    [$offline] = upgradablePod('0.2.1');
    $offline->update(['status' => 'offline']);

    $this->artisan('lifna:upgrade-pod-agents', ['--server' => $current->slug])
        ->expectsOutputToContain("{$current->slug}: Already on v0.3.0; the target is v0.3.0.")
        ->doesntExpectOutputToContain('Every Pod is on')
        ->assertSuccessful();

    $this->artisan('lifna:upgrade-pod-agents', ['--server' => $offline->slug])
        ->expectsOutputToContain("{$offline->slug}: It is offline")
        ->assertSuccessful();

    expect(PodJob::count())->toBe(0);
});

test('the servers page warns when the agent pin is older than the minimum', function (): void {
    config(['lifna.pod.agent_version' => 'v0.3.1', 'lifna.pod.agent_minimum_version' => 'v0.3.3']);
    upgradablePod('0.3.1');
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    $this->actingAs($admin)->get(route('admin.servers'))
        ->assertOk()
        ->assertSee('LIFNA_POD_AGENT_VERSION is v0.3.1, older than v0.3.3');
});

test('nothing is sent when auto upgrade is off, unless one pod is named', function (): void {
    config(['lifna.pod.auto_upgrade' => false]);
    [$server] = upgradablePod('0.2.1');

    $this->artisan('lifna:upgrade-pod-agents')->assertSuccessful();
    expect(PodJob::count())->toBe(0);

    $this->artisan('lifna:upgrade-pod-agents', ['--server' => $server->slug])->assertSuccessful();
    expect(PodJob::where('server_id', $server->id)->count())->toBe(1);
});

test('no job is sent when the release has no checksums', function (): void {
    config(['lifna.pod.agent_version' => 'v0.9.9']);
    upgradablePod('0.2.1');

    $result = app(PodAgentUpgradeService::class)->dispatchDue();

    expect(PodJob::count())->toBe(0)
        ->and($result['skipped']['*'])->toContain('checksums.txt');
});

test('heartbeats record a pending restart and the last upgrade outcome', function (): void {
    [$server, $secret] = upgradablePod('0.2.1');

    upgradeHeartbeat($this, $server, $secret, [
        'reboot_required' => true,
        'agent_upgrade' => ['version' => 'v0.3.0', 'from' => '0.2.1', 'status' => 'rolled_back', 'error' => 'the new agent did not check in', 'finished_at' => 1_800_000_000],
    ])->assertOk();

    $server->refresh();
    expect($server->reboot_required)->toBeTrue()
        ->and($server->agent_upgrade['status'])->toBe('rolled_back');

    upgradeHeartbeat($this, $server, $secret, [])->assertOk();
    expect($server->fresh()->reboot_required)->toBeFalse()
        ->and($server->fresh()->agent_upgrade['status'])->toBe('rolled_back');
});

test('core accepts every capability a v0.3.5 agent reports, when it enrols and when it checks in', function (): void {
    // Verbatim from lifna-pod v0.3.5. An agent whose report is refused never checks in, so its upgrade rolls back.
    $capabilities = [
        'agent.upgrade@1', 'database.ensure@1', 'environment.backup@1', 'environment.drush@1', 'environment.ensure@1', 'environment.exec@1',
        'environment.health@1', 'environment.refresh-runner@1', 'environment.refresh-runner@2', 'environment.restore@1', 'environment.start@1',
        'environment.stop@1', 'git.fetch@1', 'git.push@1', 'pod.reconcile@1', 'resources.remove@1',
    ];
    [$server, $secret] = upgradablePod('0.3.1');

    upgradeHeartbeat($this, $server, $secret, ['pod_version' => '0.3.5', 'capabilities' => $capabilities])->assertOk();
    expect($server->fresh()->pod_version)->toBe('0.3.5')
        ->and($server->fresh()->capabilities)->toBe($capabilities);

    $service = app(PodEnrolmentService::class);
    $this->postJson('/api/pod/v1/enrol', [
        'token' => $service->issueToken($service->register('Fresh Pod')),
        'public_key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
        'pod_version' => '0.3.5',
        'protocol_versions' => ['1.0'],
        'capabilities' => $capabilities,
        'capacity' => ['cpu_cores' => 2, 'load_1m' => 0, 'memory_bytes' => 1, 'memory_used_bytes' => 0, 'disk_bytes' => 1, 'disk_used_bytes' => 0, 'containers' => 0],
    ])->assertCreated();
});

test('the join command installs the minimum agent when the pin is older', function (): void {
    config(['lifna.pod.agent_version' => 'v0.2.2', 'lifna.pod.agent_minimum_version' => 'v0.3.0', 'lifna.pod.core_url' => 'https://core.test']);
    Http::fake(['releases.test/*' => Http::response('ok')]);
    [$server] = upgradablePod('0.2.1');

    expect(app(App\Services\Infrastructure\PodHostService::class)->joinCommand($server))
        ->toContain('v0.3.0')->not->toContain('v0.2.2');
});

test('heartbeats with a malformed upgrade outcome are refused', function (): void {
    [$server, $secret] = upgradablePod('0.2.1');

    upgradeHeartbeat($this, $server, $secret, ['agent_upgrade' => ['version' => 'v0.3.0', 'status' => 'hacked', 'finished_at' => 1]])
        ->assertStatus(422);
});

test('a release that rolled back is not retried until forced or replaced', function (): void {
    [$server] = upgradablePod('0.2.1');
    $server->update(['agent_upgrade' => ['version' => 'v0.3.0', 'status' => 'rolled_back', 'error' => 'no check-in', 'finished_at' => 1]]);

    $this->artisan('lifna:upgrade-pod-agents')->assertSuccessful();
    expect(PodJob::count())->toBe(0);

    $this->artisan('lifna:upgrade-pod-agents', ['--force' => true])->assertSuccessful();
    expect(PodJob::count())->toBe(1);
});

test('a pod that just took the upgrade is given time to restart before another is sent', function (): void {
    [$server] = upgradablePod('0.2.1');
    app(PodAgentUpgradeService::class)->dispatchDue();
    PodJob::query()->update(['status' => 'succeeded', 'finished_at' => now()]);

    app(PodAgentUpgradeService::class)->dispatchDue();
    expect(PodJob::count())->toBe(1);

    $this->travel(11)->minutes();
    app(PodAgentUpgradeService::class)->dispatchDue();
    expect(PodJob::count())->toBe(2);
});

test('failed upgrades are retried at most three times per release', function (): void {
    upgradablePod('0.2.1');
    $service = app(PodAgentUpgradeService::class);

    foreach (range(1, 5) as $ignored) {
        $service->dispatchDue();
        PodJob::whereIn('status', ['queued'])->update(['status' => 'failed', 'finished_at' => now()]);
    }

    expect(PodJob::count())->toBe(3);
});

test('the servers page shows agent versions, upgrades and pending restarts', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    [$upgrading] = upgradablePod('0.2.1');
    [$legacy] = upgradablePod('0.2.0', canUpgrade: false);
    [$rolledBack] = upgradablePod('0.2.1');
    $rolledBack->update(['reboot_required' => true, 'agent_upgrade' => ['version' => 'v0.3.0', 'status' => 'rolled_back', 'error' => 'no check-in', 'finished_at' => 1]]);
    app(PodAgentUpgradeService::class)->dispatchDue();

    $page = $this->actingAs($admin)->get(route('admin.servers'))->assertOk();
    $text = preg_replace('/\s+/', ' ', strip_tags((string) $page->getContent()));

    expect($text)->toContain('Agent v0.2.1')
        ->toContain('Upgrading to v0.3.0')
        ->toContain('Re-enrol once to update to v0.3.0')
        ->toContain('Upgrade to v0.3.0 rolled back')
        ->toContain('Restarts at 04:00 for security updates');
});

test('a heartbeat queues the upgrade itself, so it works without the scheduler', function (): void {
    [$server, $secret] = upgradablePod('0.2.1');

    upgradeHeartbeat($this, $server, $secret, [])->assertOk();
    upgradeHeartbeat($this, $server, $secret, [])->assertOk();

    $job = PodJob::where('server_id', $server->id)->sole();
    expect($job->params['version'])->toBe('v0.3.0');
});

test('heartbeats check for upgrades at most every five minutes and not at all when turned off', function (): void {
    [$server, $secret] = upgradablePod('0.3.0');
    config(['lifna.pod.agent_version' => 'v0.9.9']);
    upgradeHeartbeat($this, $server, $secret, [])->assertOk();
    expect(PodJob::count())->toBe(0);

    config(['lifna.pod.agent_version' => 'v0.3.0', 'lifna.pod.auto_upgrade' => false]);
    [$other, $otherSecret] = upgradablePod('0.2.1');
    upgradeHeartbeat($this, $other, $otherSecret, [])->assertOk();
    expect(PodJob::count())->toBe(0);
});

test('an upgrade job that failed before the pod could report it is shown on the servers page', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    [$server] = upgradablePod('0.2.1');
    app(PodAgentUpgradeService::class)->dispatchDue();
    PodJob::query()->update(['status' => 'failed', 'error' => 'downloading the release: HTTP 404', 'finished_at' => now()]);

    $page = (string) $this->actingAs($admin)->get(route('admin.servers'))->getContent();

    expect(preg_replace('/\s+/', ' ', strip_tags($page)))->toContain('Upgrade to v0.3.0 failed: downloading the release: HTTP 404');
});

test('the servers page follows an agent upgrade through its steps until the pod checks in on the new release', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    [$server] = upgradablePod('0.2.1');
    app(PodAgentUpgradeService::class)->dispatchDue();
    $job = PodJob::where('server_id', $server->id)->sole();
    $text = fn (): string => preg_replace('/\s+/', ' ', strip_tags((string) $this->actingAs($admin)->get(route('admin.servers'))->getContent()));

    expect($text())->toContain('Step 1 of 3 · Queued');

    $job->update(['status' => 'running', 'started_at' => now(), 'progress' => 40]);
    expect($text())->toContain('Step 2 of 3 · Installing on the Pod · 40%');
    $this->actingAs($admin)->getJson(route('admin.servers.progress'))->assertOk()
        ->assertJsonPath('servers.' . $server->slug, fn (string $html): bool => str_contains($html, 'Installing on the Pod'));

    $job->update(['status' => 'succeeded', 'finished_at' => now()]);
    expect($text())->toContain('Step 3 of 3 · Waiting for check-in');

    $server->update(['pod_version' => '0.3.0']);
    expect($text())->not->toContain('Waiting for check-in');
    $this->actingAs($admin)->getJson(route('admin.servers.progress'))->assertOk()->assertExactJson(['servers' => []]);
});

test('a rolled back upgrade stops showing progress', function (): void {
    [$server] = upgradablePod('0.2.1');
    app(PodAgentUpgradeService::class)->dispatchDue();
    PodJob::where('server_id', $server->id)->update(['status' => 'succeeded', 'finished_at' => now()]);
    $server->update(['agent_upgrade' => ['version' => 'v0.3.0', 'status' => 'rolled_back', 'error' => 'no check-in', 'finished_at' => now()->getTimestamp()]]);

    expect(app(App\Services\PodAgentProgress::class)->forServers(collect([$server->fresh()]), 'v0.3.0'))->toBeEmpty();
});
