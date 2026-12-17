<?php

use App\Services\RunnerImageResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config(['lifna.docker.resolve_runner_digests' => true]);
    Cache::flush();
});

function fakeGhcr(string $digest, int $status = 200): void
{
    Http::fake([
        'ghcr.io/token*' => Http::response(['token' => 'anon']),
        'ghcr.io/v2/*' => Http::response('', $status, $status === 200 ? ['Docker-Content-Digest' => $digest] : []),
    ]);
}

test('a runner tag is pinned to the digest it points at on ghcr', function (): void {
    $digest = 'sha256:' . str_repeat('c', 64);
    fakeGhcr($digest);

    expect(app(RunnerImageResolver::class)->resolve('ghcr.io/lifnaio/drupal-runner:8.4'))
        ->toBe("ghcr.io/lifnaio/drupal-runner:8.4@{$digest}");

    Http::assertSent(fn ($request): bool => $request->method() === 'HEAD'
        && $request->url() === 'https://ghcr.io/v2/lifnaio/drupal-runner/manifests/8.4'
        && $request->hasHeader('Authorization', 'Bearer anon'));
});

test('one lookup serves every environment in a rollout', function (): void {
    fakeGhcr('sha256:' . str_repeat('d', 64));
    $resolver = app(RunnerImageResolver::class);

    $resolver->resolve('ghcr.io/lifnaio/drupal-runner:8.4');
    $resolver->resolve('ghcr.io/lifnaio/drupal-runner:8.4');

    Http::assertSentCount(2);
});

test('pinned, local and switched-off images are left as they are', function (): void {
    Http::fake();
    $resolver = app(RunnerImageResolver::class);
    $pinned = 'ghcr.io/lifnaio/drupal-runner:8.4@sha256:' . str_repeat('e', 64);

    expect($resolver->resolve($pinned))->toBe($pinned)
        ->and($resolver->resolve('lifna/drupal-runner:8.4'))->toBe('lifna/drupal-runner:8.4');

    config(['lifna.docker.resolve_runner_digests' => false]);
    expect($resolver->resolve('ghcr.io/lifnaio/drupal-runner:8.4'))->toBe('ghcr.io/lifnaio/drupal-runner:8.4');

    Http::assertNothingSent();
});

test('the tag is used when the registry cannot be reached', function (): void {
    fakeGhcr('', 503);

    expect(app(RunnerImageResolver::class)->resolve('ghcr.io/lifnaio/drupal-runner:8.4'))
        ->toBe('ghcr.io/lifnaio/drupal-runner:8.4');
});
