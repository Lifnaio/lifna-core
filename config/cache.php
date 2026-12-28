<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return [
    // Spelled out so framework upgrades can't rename every key and drop what is cached.
    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'laravel'), '_') . '_cache_'),

    'stores' => [
        // Only tests use this store. Serialising makes them see what a real cache gives back.
        'array' => ['driver' => 'array', 'serialize' => true],
    ],

    // Lifna caches arrays and plain values only. Refusing objects means a tampered cache can't run code.
    'serializable_classes' => false,
];
