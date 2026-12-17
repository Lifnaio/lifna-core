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

test('a frozen target holds until the rollout ends, and a failed lookup is reported', function (): void {
    $digest = 'sha256:' . str_repeat('a', 64);
    fakeGhcr($digest);
    $resolver = app(RunnerImageResolver::class);
    $pinned = 'ghcr.io/lifnaio/drupal-runner:8.3@sha256:' . str_repeat('b', 64);

    $frozen = $resolver->freeze(['ghcr.io/lifnaio/drupal-runner:8.4', $pinned, 'lifna/drupal-runner:8.4']);

    expect($frozen['pinned'])->toBe(['ghcr.io/lifnaio/drupal-runner:8.4' => "ghcr.io/lifnaio/drupal-runner:8.4@{$digest}", $pinned => $pinned])
        ->and(array_keys($frozen['failed']))->toBe(['lifna/drupal-runner:8.4'])
        ->and($resolver->resolve('ghcr.io/lifnaio/drupal-runner:8.4'))->toBe("ghcr.io/lifnaio/drupal-runner:8.4@{$digest}");

    $resolver->unfreeze();
    expect($resolver->resolve($pinned))->toBe($pinned);
});

test('minimum php versions come from the rollout first, then config', function (): void {
    config(['lifna.docker.runner_minimum_php' => '8.3.30, 8.4.19']);
    $resolver = app(RunnerImageResolver::class);

    expect($resolver->minimumPhpFor('8.3'))->toBe('8.3.30')
        ->and($resolver->minimumPhpFor('8.5'))->toBeNull();

    $resolver->requireMinimumPhp(RunnerImageResolver::parseMinimumPhp('8.3.31 bogus'));
    expect($resolver->minimumPhpFor('8.3'))->toBe('8.3.31');
});

test('the migration adds and removes the runner update columns', function (): void {
    $migration = require database_path('migrations/2026_12_17_200000_add_runner_update_outcome_to_environments.php');

    expect(Illuminate\Support\Facades\Schema::hasColumns('environments', ['runner_update_outcome', 'runner_update_message', 'runner_update_at']))->toBeTrue();
    $migration->down();
    expect(Illuminate\Support\Facades\Schema::hasColumn('environments', 'runner_update_outcome'))->toBeFalse();
    $migration->up();
    expect(Illuminate\Support\Facades\Schema::hasColumn('environments', 'runner_update_outcome'))->toBeTrue();
});
