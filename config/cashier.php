<?php

declare(strict_types=1);

return [
    'key' => env('STRIPE_KEY'),
    'secret' => env('STRIPE_SECRET'),
    'webhook' => [
        'secret' => env('STRIPE_WEBHOOK_SECRET'),
        'tolerance' => env('STRIPE_WEBHOOK_TOLERANCE', 300),
    ],
    'model' => App\Models\User::class,
    'path' => env('CASHIER_PATH', 'stripe'),
    'logger' => null,
    'currency' => env('CASHIER_CURRENCY', 'gbp'),
    'currency_locale' => env('CASHIER_CURRENCY_LOCALE', 'en_GB'),
    'payment_urls' => [
        'success' => env('CASHIER_PAYMENT_SUCCESS_URL', '/dashboard'),
        'cancel' => env('CASHIER_PAYMENT_CANCEL_URL', '/billing'),
    ],
];
