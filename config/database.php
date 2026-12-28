<?php

use Illuminate\Support\Str;

// Laravel sets these before connecting, which phpredis only allows from 6.0 (Ubuntu 24.04 ships 5.3).
// Laravel 11 also hands backoff_algorithm over as-is, and phpredis only takes its own integer constants.
$redisRetryOptions = [];
if (version_compare((string) phpversion('redis'), '6.0', '>=')) {
    $backoffAlgorithm = 'Redis::BACKOFF_ALGORITHM_' . strtoupper((string) env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'));
    $redisRetryOptions = [
        'max_retries' => (int) env('REDIS_MAX_RETRIES', 3),
        'backoff_algorithm' => defined($backoffAlgorithm) ? constant($backoffAlgorithm) : 0,
        'backoff_base' => (int) env('REDIS_BACKOFF_BASE', 100),
        'backoff_cap' => (int) env('REDIS_BACKOFF_CAP', 1000),
    ];
}

return [
    'default' => env('DB_CONNECTION', 'mysql'),

    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
        ],
        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'lifna'),
            'username' => env('DB_USERNAME', 'lifna'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],
        'testing' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ],
    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [
        // phpredis rather than Predis: after the cache restarts (Laravel Cloud Valkey restarts for
        // updates and wakes from scale-to-zero) phpredis reconnects on the next command, where
        // Predis throws "Error while reading line from the server" into the queue worker first.
        'client' => env('REDIS_CLIENT', 'phpredis'),
        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_') . '_database_'),
        ],
        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            // Without a limit, a cache that doesn't answer holds a page for minutes until Cloudflare gives up on it.
            'timeout' => (float) env('REDIS_TIMEOUT', 5),
            ...$redisRetryOptions,
        ],
        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'timeout' => (float) env('REDIS_TIMEOUT', 5),
            ...$redisRetryOptions,
        ],
    ],
];
