<?php

function freshDatabaseConfig(array $env = []): array
{
    $previous = [];
    foreach ($env as $key => $value) {
        $previous[$key] = getenv($key);
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    try {
        return require config_path('database.php');
    } finally {
        foreach ($previous as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
    }
}

test('redis uses phpredis unless REDIS_CLIENT says otherwise', function (): void {
    expect(freshDatabaseConfig()['redis']['client'])->toBe('phpredis')
        ->and(freshDatabaseConfig(['REDIS_CLIENT' => 'predis'])['redis']['client'])->toBe('predis');
});

test('redis connections retry with backoff on phpredis 6 and later', function (): void {
    $redis = freshDatabaseConfig(['REDIS_MAX_RETRIES' => '5', 'REDIS_BACKOFF_CAP' => '2000'])['redis'];

    if (version_compare((string) phpversion('redis'), '6.0', '<')) {
        expect($redis['default'])->not->toHaveKey('max_retries')
            ->and($redis['cache'])->not->toHaveKey('max_retries');

        return;
    }

    foreach (['default', 'cache'] as $connection) {
        expect($redis[$connection])->toMatchArray([
            'max_retries' => 5,
            'backoff_algorithm' => Redis::BACKOFF_ALGORITHM_DECORRELATED_JITTER,
            'backoff_base' => 100,
            'backoff_cap' => 2000,
        ]);
    }
});

test('an unknown backoff algorithm falls back to the phpredis default', function (): void {
    if (version_compare((string) phpversion('redis'), '6.0', '<')) {
        $this->markTestSkipped('Retry options need phpredis 6.');
    }

    $redis = freshDatabaseConfig(['REDIS_BACKOFF_ALGORITHM' => 'nonsense'])['redis'];

    expect($redis['default']['backoff_algorithm'])->toBe(Redis::BACKOFF_ALGORITHM_DEFAULT);
});

test('redis connections give up on a cache that does not answer', function (): void {
    foreach (['default', 'cache'] as $connection) {
        expect(freshDatabaseConfig()['redis'][$connection]['timeout'])->toBe(5.0)
            ->and(freshDatabaseConfig(['REDIS_TIMEOUT' => '2.5'])['redis'][$connection]['timeout'])->toBe(2.5);
    }
});
