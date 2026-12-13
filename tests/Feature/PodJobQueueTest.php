<?php

use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Services\PodEnrolmentService;
use App\Services\PodJobService;
use App\Services\PodJobSigner;
use App\Services\PodRequestVerifier;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $pair = PodJobSigner::generateKeyPair();
    config(['lifna.pod.enabled' => true, 'lifna.pod.job_signing_key' => $pair['secret']]);
    $this->jobPublicKey = base64_decode($pair['public']);
});

function jobPod(array $capabilities = ['pod.reconcile@1', 'environment.health@1']): array
{
    $pair = sodium_crypto_sign_keypair();
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Job Pod');
    $service->enrol($service->issueToken($server), [
        'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
        'pod_version' => '0.1.0',
        'protocol_versions' => ['1.0'],
        'capabilities' => $capabilities,
        'capacity' => ['cpu_cores' => 2, 'load_1m' => 0, 'memory_bytes' => 1, 'memory_used_bytes' => 0, 'disk_bytes' => 1, 'disk_used_bytes' => 0, 'containers' => 0],
    ]);

    return [$server->fresh(), sodium_crypto_sign_secretkey($pair)];
}

function podPost($test, Server $server, string $secret, string $uri, array $payload)
{
    $body = json_encode($payload);
    $ts = (string) now()->getTimestamp();
    $nonce = Str::random(32);
    $sig = sodium_crypto_sign_detached(PodRequestVerifier::canonical('POST', $uri, $ts, $nonce, $body), $secret);

    return $test->call('POST', $uri, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LIFNA_POD' => (string) $server->id, 'HTTP_X_LIFNA_TIMESTAMP' => $ts,
        'HTTP_X_LIFNA_NONCE' => $nonce, 'HTTP_X_LIFNA_SIGNATURE' => base64_encode($sig),
    ], $body);
}

test('enrolment hands the pod core\'s job signing public key', function (): void {
    $service = app(PodEnrolmentService::class);
    $server = $service->register('Pinned');

    $this->postJson('/api/pod/v1/enrol', [
        'token' => $service->issueToken($server), 'public_key' => base64_encode(random_bytes(32)),
        'pod_version' => '0.1.0', 'protocol_versions' => ['1.0'], 'capabilities' => [],
        'capacity' => ['cpu_cores' => 1, 'load_1m' => 0, 'memory_bytes' => 1, 'memory_used_bytes' => 0, 'disk_bytes' => 1, 'disk_used_bytes' => 0, 'containers' => 0],
    ])->assertCreated()->assertJsonPath('job_signing_public_key', base64_encode((string) $this->jobPublicKey));
});

test('jobs are only queued for operations the pod advertised', function (): void {
    [$server] = jobPod(['pod.reconcile@1']);

    app(PodJobService::class)->dispatch($server, 'environment.health');
})->throws(InvalidArgumentException::class, 'has not advertised');

test('a pod never gets jobs for environments it does not host', function (): void {
    [$server] = jobPod();
    $env = Environment::factory()->for(Site::factory())->create();

    app(PodJobService::class)->dispatch($server, 'environment.health', [], $env);
})->throws(InvalidArgumentException::class, 'not hosted');

test('dispatch with the same idempotency key returns the existing job', function (): void {
    [$server] = jobPod();
    $jobs = app(PodJobService::class);

    $a = $jobs->dispatch($server, 'pod.reconcile', idempotencyKey: 'reconcile-1');
    $b = $jobs->dispatch($server, 'pod.reconcile', idempotencyKey: 'reconcile-1');

    expect($a->id)->toBe($b->id)->and(PodJob::count())->toBe(1);
});

test('a pod leases a signed job, reports progress and completes it', function (): void {
    [$server, $secret] = jobPod();
    $env = Environment::factory()->for(Site::factory())->create(['server_id' => $server->id]);
    $job = app(PodJobService::class)->dispatch($server, 'environment.health', ['container' => 'lifna-acme-main'], $env);

    $lease = podPost($this, $server, $secret, '/api/pod/v1/jobs/lease', [])->assertOk()->json('job');
    expect(sodium_crypto_sign_verify_detached(base64_decode((string) $lease['signature']), "lifna-job-v1\n" . $lease['envelope'], (string) $this->jobPublicKey))->toBeTrue();
    $envelope = json_decode((string) $lease['envelope'], true);
    expect($envelope['job_id'])->toBe($job->job_id)
        ->and($envelope['pod_id'])->toBe($server->id)
        ->and($envelope['params']['container'])->toBe('lifna-acme-main')
        ->and($envelope['attempt'])->toBe(1);

    podPost($this, $server, $secret, "/api/pod/v1/jobs/{$job->job_id}/events", [
        'sequence' => 1, 'progress' => 50, 'step' => 'inspect',
        'logs' => [['level' => 'info', 'message' => 'checking with token ghp_abcdefghijklmnopqrstuvwxyz0123456789']],
    ])->assertOk()->assertJson(['cancel' => false]);
    expect($job->fresh()->status)->toBe('running')
        ->and($job->fresh()->progress)->toBe(50)
        ->and($job->fresh()->log)->not->toContain('ghp_abcdefghijklmnopqrstuvwxyz0123456789');

    podPost($this, $server, $secret, "/api/pod/v1/jobs/{$job->job_id}/complete", ['status' => 'succeeded', 'result' => ['running' => true]])
        ->assertOk();
    expect($job->fresh()->status)->toBe('succeeded')->and($job->fresh()->result)->toBe(['running' => true]);

    podPost($this, $server, $secret, '/api/pod/v1/jobs/lease', [])->assertOk()->assertJsonPath('job', null);
});

test('a pod cannot report on another pod\'s job', function (): void {
    [$server] = jobPod();
    [$other, $otherSecret] = jobPod();
    $job = app(PodJobService::class)->dispatch($server, 'pod.reconcile');
    app(PodJobService::class)->lease($server);

    podPost($this, $other, $otherSecret, "/api/pod/v1/jobs/{$job->job_id}/complete", ['status' => 'succeeded'])->assertNotFound();
});

test('cancellation reaches the pod on its next event', function (): void {
    [$server, $secret] = jobPod();
    $job = app(PodJobService::class)->dispatch($server, 'pod.reconcile');
    app(PodJobService::class)->lease($server);
    app(PodJobService::class)->cancel($job->fresh());

    podPost($this, $server, $secret, "/api/pod/v1/jobs/{$job->job_id}/events", ['sequence' => 1, 'logs' => []])
        ->assertJson(['cancel' => true]);
});

test('expired leases retry idempotent jobs and mark others lost', function (): void {
    [$server] = jobPod();
    $jobs = app(PodJobService::class);
    $safe = $jobs->dispatch($server, 'pod.reconcile');
    $unsafe = $jobs->dispatch($server, 'environment.health', idempotent: false);
    $jobs->lease($server);
    $jobs->lease($server);

    $this->travel(3)->minutes();
    $this->artisan('lifna:sweep-pod-jobs')->assertSuccessful();

    expect($safe->fresh()->status)->toBe('queued')
        ->and($unsafe->fresh()->status)->toBe('lost');
});

test('leasing refuses to run without a job signing key', function (): void {
    [$server, $secret] = jobPod();
    app(PodJobService::class)->dispatch($server, 'pod.reconcile');
    config(['lifna.pod.job_signing_key' => null]);

    podPost($this, $server, $secret, '/api/pod/v1/jobs/lease', [])->assertStatus(503);
    expect(PodJob::first()->status)->toBe('queued');
});
