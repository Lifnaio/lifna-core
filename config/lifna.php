<?php

return [
    'domain' => env('LIFNA_DOMAIN', 'lifna.io'),
    'base_price_pence' => env('LIFNA_BASE_PRICE_PENCE', 2500),
    'free_trial_days' => (int) env('LIFNA_FREE_TRIAL_DAYS', 60),
    'max_preview_environments' => (int) env('LIFNA_MAX_PREVIEW_ENVIRONMENTS', 5),
    // Empty env value falls back to storage/app/* — only override in production
    'sites_path' => env('LIFNA_SITES_PATH') ?: storage_path('app/sites'),
    'backups_path' => env('LIFNA_BACKUPS_PATH') ?: storage_path('app/backups'),
    'exports_path' => env('LIFNA_EXPORTS_PATH') ?: storage_path('app/exports'),
    'git_repo_path' => env('LIFNA_GIT_REPO_PATH') ?: storage_path('app/repos'),
    'provisioning_driver' => env('LIFNA_PROVISIONING_DRIVER', 'mock'),

    // Real provisioning (Docker)
    'docker' => [
        'network' => env('LIFNA_DOCKER_NETWORK', 'lifna-net'),
        'runner_image' => env('LIFNA_RUNNER_IMAGE', 'lifna/drupal-runner:1.0'),
        'binary' => env('LIFNA_DOCKER_BIN', 'docker'),
    ],
    'local_port' => (int) env('LIFNA_LOCAL_PORT', 8080),

    'usage_limits' => [
        'visits' => 20000,
        'db_mb' => 1024,
        'files_mb' => 10240,
        'bandwidth_mb' => 102400,
        'preview_envs' => 5,
    ],

    'warning_threshold' => 0.80,
    'overlimit_threshold' => 1.00,

    'backup_retention_days' => 30,
    'export_expiry_hours' => 24,
    'deletion_retention_days' => 30,
];
