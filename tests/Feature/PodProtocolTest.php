<?php

use App\Models\Agency;
use App\Models\PodEnrolmentToken;
use App\Models\Server;
use App\Services\PodEnrolmentService;
use App\Services\PodRequestVerifier;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config(['lifna.pod.enabled' => true]);
});

function podKeys(): array
{
    $pair = sodium_crypto_sign_keypair();

    return [base64_encode(sodium_crypto_sign_publickey($pair)), sodium_crypto_sign_secretkey($pair)];
}

function podReport(array $overrides = []): array
{
    return array_merge([
        'pod_version' => '0.1.0',
        'capabilities' => ['environment.health@1', 'pod.reconcile@1'],
        'capacity' => [
            'cpu_cores' => 4, 'load_1m' => 0.4,
            'memory_bytes' => 8_000_000_000, 'memory_used_bytes' => 2_000_000_000,
            'disk_bytes' => 160_000_000_000, 'disk_used_bytes' => 40_000_000_000,
            'containers' => 12,
        ],
    ], $overrides);
}

function enrolledPod(): array
{
    [$public, $secret] = podKeys();
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Pod One');
    $service->enrol($service->issueToken($server), podReport(['public_key' => $public, 'protocol_versions' => ['1.0']]));

    return [$server->fresh(), $secret];
}

function signedPodHeaders(Server $server, string $secret, string $body, ?string $nonce = null, ?int $timestamp = null, string $uri = '/api/pod/v1/heartbeat'): array
{
    $timestamp ??= now()->getTimestamp();
    $nonce ??= Str::random(32);
    $signature = sodium_crypto_sign_detached(PodRequestVerifier::canonical('POST', $uri, (string) $timestamp, $nonce, $body), $secret);

    return [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LIFNA_POD' => (string) $server->id,
        'HTTP_X_LIFNA_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_LIFNA_NONCE' => $nonce,
        'HTTP_X_LIFNA_SIGNATURE' => base64_encode($signature),
    ];
}

test('pods behind one address keep checking in while they poll for jobs', function (): void {
    $pair = App\Services\PodJobSigner::generateKeyPair();
    config(['lifna.pod.job_signing_key' => $pair['secret']]);
    $pods = [enrolledPod(), enrolledPod(), enrolledPod()];
    $send = (fn (Server $server, string $secret, string $uri, string $body) => $this->call('POST', $uri, [], [], [], signedPodHeaders($server, $secret, $body, uri: $uri), $body));

    // One minute of three idle Pods, each polling every five seconds.
    foreach ($pods as [$server, $secret]) {
        foreach (range(1, 12) as $poll) {
            $send($server, $secret, '/api/pod/v1/jobs/lease', '{}')->assertOk();
        }
    }
    foreach ($pods as [$server, $secret]) {
        $send($server, $secret, '/api/pod/v1/heartbeat', (string) json_encode(podReport()))->assertOk();
    }

    $service = app(PodEnrolmentService::class);
    $this->postJson('/api/pod/v1/enrol', podReport(['token' => $service->issueToken($pods[0][0]), 'public_key' => podKeys()[0], 'protocol_versions' => ['1.0']]))
        ->assertCreated();
});

test('one pod cannot send heartbeats without limit', function (): void {
    [$server, $secret] = enrolledPod();
    $body = (string) json_encode(podReport());
    $beat = fn () => $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], signedPodHeaders($server, $secret, $body), $body);

    foreach (range(1, 30) as $n) {
        $beat()->assertOk();
    }
    $beat()->assertStatus(429);
});

test('pod endpoints are hidden while the protocol flag is off', function (): void {
    config(['lifna.pod.enabled' => false]);

    $this->postJson('/api/pod/v1/enrol', [])->assertNotFound();
    $this->postJson('/api/pod/v1/heartbeat', [])->assertNotFound();
});

test('a pod enrols once with a token and its public key', function (): void {
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Hetzner Pod 1', 'production');
    $token = $service->issueToken($server);
    [$public] = podKeys();

    $this->postJson('/api/pod/v1/enrol', podReport(['token' => $token, 'public_key' => $public, 'protocol_versions' => ['1.0']]))
        ->assertCreated()
        ->assertJson(['server_id' => $server->id, 'protocol_version' => '1.0']);

    $server->refresh();
    expect($server->status)->toBe('active')
        ->and($server->pod_public_key)->toBe($public)
        ->and($server->capacity['cpu_cores'])->toBe(4)
        ->and(PodEnrolmentToken::first()->token_hash)->toBe(hash('sha256', $token));

    $this->postJson('/api/pod/v1/enrol', podReport(['token' => $token, 'public_key' => $public, 'protocol_versions' => ['1.0']]))
        ->assertUnauthorized();
});

test('enrolment is refused while core has no job signing key, leaving the token usable', function (): void {
    config(['lifna.pod.job_signing_key' => null]);
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Keyless Pod');
    $token = $service->issueToken($server);
    [$public] = podKeys();

    $this->postJson('/api/pod/v1/enrol', podReport(['token' => $token, 'public_key' => $public, 'protocol_versions' => ['1.0']]))
        ->assertStatus(503)
        ->assertJson(['error' => 'Core has no job signing key configured.']);
    expect($server->fresh()->status)->toBe('pending')
        ->and(PodEnrolmentToken::first()->used_at)->toBeNull();
});

test('expired enrolment tokens are refused', function (): void {
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Late Pod');
    $token = $service->issueToken($server);
    $this->travel(16)->minutes();
    [$public] = podKeys();

    $this->postJson('/api/pod/v1/enrol', podReport(['token' => $token, 'public_key' => $public, 'protocol_versions' => ['1.0']]))
        ->assertUnauthorized();
    expect($server->fresh()->status)->toBe('pending');
});

test('enrolment rejects bad keys and unsupported protocol versions', function (): void {
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Odd Pod');
    [$public] = podKeys();

    $this->postJson('/api/pod/v1/enrol', podReport(['token' => $service->issueToken($server), 'public_key' => base64_encode('short'), 'protocol_versions' => ['1.0']]))
        ->assertStatus(422);
    $this->postJson('/api/pod/v1/enrol', podReport(['token' => $service->issueToken($server), 'public_key' => $public, 'protocol_versions' => ['2.0']]))
        ->assertStatus(426);
});

test('the control-plane host never gets an enrolment token', function (): void {
    app(PodEnrolmentService::class)->issueToken(Server::local());
})->throws(InvalidArgumentException::class);

test('a signed heartbeat updates capacity and status', function (): void {
    [$server, $secret] = enrolledPod();
    $server->update(['status' => 'degraded']);
    $body = json_encode(podReport(['pod_version' => '0.2.0']));

    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], signedPodHeaders($server, $secret, $body), $body)
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    expect($server->fresh()->pod_version)->toBe('0.2.0')
        ->and($server->fresh()->status)->toBe('active');
});

test('a replayed heartbeat nonce is refused', function (): void {
    [$server, $secret] = enrolledPod();
    $body = json_encode(podReport());
    $headers = signedPodHeaders($server, $secret, $body);

    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], $headers, $body)->assertOk();
    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], $headers, $body)->assertUnauthorized();
});

test('heartbeats outside the clock skew are refused', function (): void {
    [$server, $secret] = enrolledPod();
    $body = json_encode(podReport());

    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], signedPodHeaders($server, $secret, $body, timestamp: now()->getTimestamp() - 120), $body)
        ->assertUnauthorized();
});

test('a heartbeat signed by another key or with a changed body is refused', function (): void {
    [$server, $secret] = enrolledPod();
    [, $otherSecret] = podKeys();
    $body = json_encode(podReport());

    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], signedPodHeaders($server, $otherSecret, $body), $body)->assertUnauthorized();

    $tampered = json_encode(podReport(['pod_version' => '9.9.9']));
    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], signedPodHeaders($server, $secret, $body), $tampered)->assertUnauthorized();
});

test('a revoked pod is refused and keeps no key', function (): void {
    [$server, $secret] = enrolledPod();
    app(PodEnrolmentService::class)->revoke($server);
    $body = json_encode(podReport());

    $this->call('POST', '/api/pod/v1/heartbeat', [], [], [], signedPodHeaders($server, $secret, $body), $body)->assertUnauthorized();
    expect($server->fresh()->pod_public_key)->toBeNull()
        ->and($server->fresh()->isRevoked())->toBeTrue();
});

test('pods that stop heartbeating become degraded then offline', function (): void {
    [$server] = enrolledPod();

    $this->travel(2)->minutes();
    $this->artisan('lifna:mark-stale-pods')->assertSuccessful();
    expect($server->fresh()->status)->toBe('degraded');

    $this->travel(5)->minutes();
    $this->artisan('lifna:mark-stale-pods')->assertSuccessful();
    expect($server->fresh()->status)->toBe('offline');
});

test('the register command creates a customer pod and prints a token', function (): void {
    $agency = Agency::factory()->create();

    $this->artisan('lifna:pod-register', ['name' => 'Customer Pod', '--pool' => 'dedicated', '--agency' => $agency->id])
        ->expectsOutputToContain('lpe_')
        ->assertSuccessful();

    $server = Server::where('slug', 'customer-pod')->firstOrFail();
    expect($server->agency_id)->toBe($agency->id)
        ->and($server->pool)->toBe('dedicated')
        ->and($server->status)->toBe('pending');
});

test('the revoke command refuses the control-plane host', function (): void {
    Server::local();

    $this->artisan('lifna:pod-revoke', ['slug' => Server::LOCAL_SLUG])->assertFailed();
    expect(Server::local()->isRevoked())->toBeFalse();
});
