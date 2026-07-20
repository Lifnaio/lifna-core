<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\ShellTokenService;

beforeEach(function (): void {
    config()->set('lifna.shell.token_secret', 'test-secret-very-long-string-for-hmac');
    config()->set('lifna.shell.session_ttl_seconds', 300);
});

test('mint produces a verifiable token with all expected claims', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $svc = new ShellTokenService;
    $minted = $svc->mint($user, $env, 'lifna-test-main');

    expect($minted['token'])->toBeString();
    expect($minted['jti'])->toBeString();

    $payload = $svc->verify($minted['token']);
    expect($payload['sub'])->toBe($user->id);
    expect($payload['env'])->toBe($env->id);
    expect($payload['container'])->toBe('lifna-test-main');
    expect($payload['jti'])->toBe($minted['jti']);
});

test('verify rejects tokens signed with a different secret', function (): void {
    $user = User::factory()->create();
    $env = Environment::factory()->create();

    config()->set('lifna.shell.token_secret', 'secret-A');
    $token = (new ShellTokenService)->mint($user, $env, 'c1')['token'];

    config()->set('lifna.shell.token_secret', 'secret-B');
    expect((new ShellTokenService)->verify($token))->toBeNull();
});

test('verify rejects expired tokens', function (): void {
    $user = User::factory()->create();
    $env = Environment::factory()->create();

    $minted = (new ShellTokenService)->mint($user, $env, 'c1', ttl: 1);
    sleep(2);

    expect((new ShellTokenService)->verify($minted['token']))->toBeNull();
});

test('verify rejects malformed tokens', function (): void {
    $svc = new ShellTokenService;
    expect($svc->verify('not-a-token'))->toBeNull();
    expect($svc->verify('only-one-part'))->toBeNull();
    expect($svc->verify('header.invalid-base64!@#'))->toBeNull();
});

test('verify rejects tokens with tampered payloads', function (): void {
    $user = User::factory()->create();
    $env = Environment::factory()->create();

    $minted = (new ShellTokenService)->mint($user, $env, 'c1');
    [$body, $sig] = explode('.', (string) $minted['token']);
    // Tamper with body — sig won't match.
    $tampered = rtrim(strtr(base64_encode('{"jti":"x","exp":9999999999,"sub":1}'), '+/', '-_'), '=') . '.' . $sig;

    expect((new ShellTokenService)->verify($tampered))->toBeNull();
});

test('mint throws if no secret is configured', function (): void {
    config()->set('lifna.shell.token_secret');
    $user = User::factory()->create();
    $env = Environment::factory()->create();

    expect(fn (): array => (new ShellTokenService)->mint($user, $env, 'c1'))
        ->toThrow(RuntimeException::class);
});
