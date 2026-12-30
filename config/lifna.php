<?php

declare(strict_types=1);

return [
    'domain' => env('LIFNA_DOMAIN', 'lifna.io'),
    'test_site_domain' => env('LIFNA_TEST_SITE_DOMAIN', 'lifna.site'),
    'marketing_domain' => env('LIFNA_MARKETING_DOMAIN', 'lifna.io'),
    // The one origin search engines should index. Not APP_URL: previews and staging copy APP_URL's
    // shape but must never claim to be the real site, so they fall back to this production default.
    'canonical_url' => env('LIFNA_CANONICAL_URL', 'https://cloud.lifna.io'),
    'base_price_pence' => (int) env('LIFNA_BASE_PRICE_PENCE', 2500),
    // Recurring monthly Stripe price for the Live plan. The owner's "default" subscription carries one unit per paid site.
    'live_plan_stripe_price_id' => env('LIFNA_LIVE_PLAN_STRIPE_PRICE_ID'),
    'agency_seat_price_pence' => (int) env('LIFNA_AGENCY_SEAT_PRICE_PENCE', 500),
    'agency_seat_stripe_price_id' => env('LIFNA_AGENCY_SEAT_STRIPE_PRICE_ID'),
    // Workspace plans: one flat Lifna fee, monthly or yearly, by number of servers. PlanCatalogue is the only reader.
    // Servers are paid separately. Nothing here changes an existing subscription: each one keeps the price it was
    // sold at, and Stripe prices are never edited, only replaced.
    'plans' => [
        // Publication control: while false, no price is shown anywhere and no plan can be bought.
        'prices_confirmed' => (bool) env('LIFNA_PLAN_PRICES_CONFIRMED', false),
        // Lets an admin open the move of one agreed customer from the per-site plan. Previews work without it.
        'moves_enabled' => (bool) env('LIFNA_PLAN_MOVES_ENABLED', false),
        // Turns on workspace subscriptions and server allowances. Off, accounts carry on exactly as before.
        'billing_enabled' => (bool) env('LIFNA_WORKSPACE_BILLING_ENABLED', false),
        'currency' => 'GBP',
        // How VAT is applied to plans and server invoices: vat_rate (server_billing.vat_percent), stripe_tax, or none for a
        // business that isn't VAT registered.
        // Empty means not decided, and checkout stays closed.
        'tax_mode' => env('LIFNA_PLAN_TAX_MODE'),
        'trial' => [
            // 0 turns trials off.
            'days' => (int) env('LIFNA_PLAN_TRIAL_DAYS', 14),
            // The trial covers the plan, never the servers, which are charged from the day they are created. With a card,
            // Stripe charges the plan when the trial ends. Without one there is nothing to charge the servers to, so only
            // turn this off where customers bring servers of their own.
            'card_required' => (bool) env('LIFNA_PLAN_TRIAL_CARD_REQUIRED', true),
        ],
        // Whether workspaces on these plans also pay the management fee in server_billing on servers Lifna creates.
        'management_fee' => (bool) env('LIFNA_PLAN_MANAGEMENT_FEE', false),
        // Days after a failed payment (or an ended trial or plan) before new servers, sites and environments and
        // automatic deployments are paused. Running sites, backups, security checks and certificates never stop.
        'grace_days' => (int) env('LIFNA_PLAN_GRACE_DAYS', 14),
        // What a new customer pays for their first months, counted from the first payment. An account discount replaces it,
        // and it doesn't apply to yearly payments.
        // Months 0 turns it off. Wait until nobody is on a launch price before changing one, because their pages read it here.
        'launch' => ['months' => (int) env('LIFNA_PLAN_LAUNCH_MONTHS', 3)],
        'tiers' => [
            'starter' => [
                'label' => 'Starter',
                'description' => 'For one server and the sites on it.',
                'servers' => (int) env('LIFNA_PLAN_STARTER_SERVERS', 1),
                'price_pence' => (int) env('LIFNA_PLAN_STARTER_PRICE_PENCE', 1500),
                'launch_price_pence' => (int) env('LIFNA_PLAN_STARTER_LAUNCH_PRICE_PENCE', 1000),
                // Paid once for twelve months. Not offered until its own Stripe price is set below.
                'yearly_price_pence' => (int) env('LIFNA_PLAN_STARTER_YEARLY_PRICE_PENCE', 15000),
                'stripe_product_id' => env('LIFNA_PLAN_STARTER_STRIPE_PRODUCT_ID'),
                'stripe_price_id' => env('LIFNA_PLAN_STARTER_STRIPE_PRICE_ID'),
                'stripe_yearly_price_id' => env('LIFNA_PLAN_STARTER_STRIPE_YEARLY_PRICE_ID'),
                // Earlier Stripe prices of this plan, monthly and yearly, comma separated, so subscriptions sold at them are still recognised.
                'previous_stripe_price_ids' => env('LIFNA_PLAN_STARTER_PREVIOUS_STRIPE_PRICE_IDS', ''),
                'available' => true,
            ],
            'professional' => [
                'label' => 'Professional',
                'description' => 'For several servers, or sites you want to keep apart.',
                'servers' => (int) env('LIFNA_PLAN_PROFESSIONAL_SERVERS', 5),
                'price_pence' => (int) env('LIFNA_PLAN_PROFESSIONAL_PRICE_PENCE', 3500),
                'launch_price_pence' => (int) env('LIFNA_PLAN_PROFESSIONAL_LAUNCH_PRICE_PENCE', 2500),
                'yearly_price_pence' => (int) env('LIFNA_PLAN_PROFESSIONAL_YEARLY_PRICE_PENCE', 35000),
                'stripe_product_id' => env('LIFNA_PLAN_PROFESSIONAL_STRIPE_PRODUCT_ID'),
                'stripe_price_id' => env('LIFNA_PLAN_PROFESSIONAL_STRIPE_PRICE_ID'),
                'stripe_yearly_price_id' => env('LIFNA_PLAN_PROFESSIONAL_STRIPE_YEARLY_PRICE_ID'),
                'previous_stripe_price_ids' => env('LIFNA_PLAN_PROFESSIONAL_PREVIOUS_STRIPE_PRICE_IDS', ''),
                'available' => true,
            ],
            'agency' => [
                'label' => 'Agency',
                'description' => 'For a portfolio of sites across many servers.',
                'servers' => (int) env('LIFNA_PLAN_AGENCY_SERVERS', 15),
                'price_pence' => (int) env('LIFNA_PLAN_AGENCY_PRICE_PENCE', 7500),
                'launch_price_pence' => (int) env('LIFNA_PLAN_AGENCY_LAUNCH_PRICE_PENCE', 5000),
                'yearly_price_pence' => (int) env('LIFNA_PLAN_AGENCY_YEARLY_PRICE_PENCE', 75000),
                'stripe_product_id' => env('LIFNA_PLAN_AGENCY_STRIPE_PRODUCT_ID'),
                'stripe_price_id' => env('LIFNA_PLAN_AGENCY_STRIPE_PRICE_ID'),
                'stripe_yearly_price_id' => env('LIFNA_PLAN_AGENCY_STRIPE_YEARLY_PRICE_ID'),
                'previous_stripe_price_ids' => env('LIFNA_PLAN_AGENCY_PREVIOUS_STRIPE_PRICE_IDS', ''),
                'available' => true,
            ],
        ],
    ],
    'free_trial_days' => (int) env('LIFNA_FREE_TRIAL_DAYS', 60),
    'max_preview_environments' => (int) env('LIFNA_MAX_PREVIEW_ENVIRONMENTS', 5),
    'default_php_version' => env('LIFNA_DEFAULT_PHP_VERSION', '8.4'),
    'supported_php_versions' => ['8.3', '8.4', '8.5'],
    // Still built and run for sites already on them, but not offered for new sites
    // or runtime changes. PHP 8.3 has upstream security support until the end of 2027.
    'legacy_php_versions' => ['8.3'],
    // Composer project templates a new site can start from. `version` pins the
    // create-project constraint so tenant installs stay reproducible; recipe
    // wreckage from untracked upgrades is far harder to heal than a stale pin.
    'site_starters' => [
        'drupal/cms' => [
            'label' => 'Drupal CMS',
            'icon' => 'lucide:sparkles',
            'tagline' => 'Recommended',
            'description' => 'Drupal with a modern admin, smart defaults and site templates you pick in the installer.',
            'highlights' => ['Pick a site template in the installer', 'SEO, forms and media recipes', 'Modern admin experience'],
            'install_profile' => 'drupal_cms_installer',
            'version' => '^2.1.0',
        ],
        'centarro/commerce-kickstart-project' => [
            'label' => 'Commerce Kickstart',
            'icon' => 'lucide:shopping-cart',
            'tagline' => 'Online store',
            'description' => 'Drupal Commerce with a storefront theme, product catalogue, cart and checkout ready to go.',
            'highlights' => ['Products, cart and checkout', 'Optional shipping recipe', 'Demo store recipe included'],
            'install_profile' => 'commerce_kickstart',
            'version' => '^5.2',
        ],
        'drupal/recommended-project' => [
            'label' => 'Drupal core',
            'icon' => 'lucide:box',
            'tagline' => 'Start from scratch',
            'description' => 'Bare Drupal with the standard profile. Add only the modules you need.',
            'highlights' => ['Standard install profile', 'Smallest codebase', 'Full control over modules'],
            'install_profile' => 'standard',
            // Drupal 12 needs PHP 8.5 and no stable Drush supports it yet.
            'version' => '^11',
        ],
    ],
    'legal' => [
        'company_name' => env('LIFNA_LEGAL_COMPANY_NAME', 'Lifna'),
        'trading_name' => env('LIFNA_LEGAL_TRADING_NAME', 'Lifna'),
        'registered_address' => env('LIFNA_LEGAL_REGISTERED_ADDRESS', 'United Kingdom'),
        'jurisdiction' => env('LIFNA_LEGAL_JURISDICTION', 'England and Wales'),
        'privacy_email' => env('LIFNA_PRIVACY_EMAIL', 'privacy@lifna.io'),
        'security_email' => env('LIFNA_SECURITY_EMAIL', 'security@lifna.io'),
        'support_email' => env('LIFNA_SUPPORT_EMAIL', 'support@lifna.io'),
        'ico_registration' => env('LIFNA_ICO_REGISTRATION', 'To be confirmed'),
        // Not environment variables: each names the text of its page, so it has to change with it.
        // terms_version also covers ServiceCommitments and is the day the terms are published. Customers who agreed to
        // earlier terms get the notice days below to agree.
        'terms_version' => '2026-12-27',
        'terms_notice_days' => 30,
        'privacy_version' => '2026-12-27',
        'dpa_version' => '2026-12-27',
    ],
    'support' => [
        'notification_email' => env('LIFNA_SUPPORT_NOTIFICATION_EMAIL', 'admin@lifna.io'),
    ],
    // The What's new page: this public repository's releases, and its open issues with the label to vote on. Blank turns votes and requests off.
    'feedback' => [
        'repository' => env('LIFNA_FEEDBACK_REPOSITORY', 'lifnaio/lifna-core'),
        'label' => env('LIFNA_FEEDBACK_LABEL', 'enhancement'),
    ],
    'ai' => [
        'openai_api_key' => env('LIFNA_OPENAI_API_KEY'),
        'openai_base_url' => env('LIFNA_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'client_task_model' => env('LIFNA_CLIENT_TASK_AI_MODEL', 'gpt-5.6-terra'),
    ],
    'features' => [
        // The older client accounts: agency markup, seats and client tasks. No longer offered. Off keeps what exists readable
        // and stops anything new being added.
        'client_access' => (bool) env('LIFNA_CLIENT_ACCESS_ENABLED', false),
        'site_tasks' => (bool) env('LIFNA_SITE_TASKS_ENABLED', false),
    ],
    'error_tracking' => [
        'enabled' => (bool) env('LIFNA_ERROR_TRACKING_ENABLED', false),
        // Events past this are only counted on their issue, never stored, so a
        // crash loop can't fill the database or flood the owner's inbox.
        'events_per_hour' => (int) env('LIFNA_ERROR_TRACKING_EVENTS_PER_HOUR', 500),
        'retention_days' => (int) env('LIFNA_ERROR_TRACKING_RETENTION_DAYS', 30),
    ],

    // Request timings the runner reports for each environment's Performance tab.
    'performance' => [
        'enabled' => (bool) env('LIFNA_PERFORMANCE_ENABLED', false),
        'retention_days' => (int) env('LIFNA_PERFORMANCE_RETENTION_DAYS', 30),
    ],
    // Lifna checks live customer sites itself; UptimeRobot watches Lifna from outside, takes the heartbeats that
    // prove the scheduler and queue workers are alive, and hosts the public status page.
    'uptime' => [
        'enabled' => (bool) env('LIFNA_UPTIME_ENABLED', true),
        'status_page_url' => env('LIFNA_STATUS_PAGE_URL'),
        'scheduler_heartbeat_url' => env('LIFNA_SCHEDULER_HEARTBEAT_URL'),
        'queue_heartbeat_url' => env('LIFNA_QUEUE_HEARTBEAT_URL'),
        // Checked only when some sites fail. If none of these answer, Lifna's own network is down: that
        // minute is recorded as unknown instead of marking customer sites down.
        'reference_urls' => array_values(array_filter(array_map(trim(...), explode(',', (string) (env('LIFNA_UPTIME_REFERENCE_URLS') ?: 'https://www.gstatic.com/generate_204,https://cloudflare.com/cdn-cgi/trace'))))),
        // Local DDEV sites resolve to 127.0.0.1. Never enable in production: it lets a customer domain
        // point checks at Lifna's own network.
        'allow_private_targets' => (bool) env('LIFNA_UPTIME_ALLOW_PRIVATE_TARGETS', false),
    ],
    // Off while New Relic is on the roadmap: hides it from site settings and stops
    // passing saved license keys to containers, so connected sites stop reporting.
    'integrations' => [
        'new_relic' => (bool) env('LIFNA_NEW_RELIC_ENABLED', false),
    ],
    // Everyone must set up an authenticator app before they can use Lifna.
    'two_factor' => [
        'required' => (bool) env('LIFNA_TWO_FACTOR_REQUIRED', true),
    ],
    'admin' => [
        'email' => env('ADMIN_EMAIL', 'admin@lifna.io'),
        'password' => env('ADMIN_PASSWORD'),
    ],
    // Empty env value falls back to storage/app/* — only override in production
    'sites_path' => env('LIFNA_SITES_PATH') ?: storage_path('app/sites'),
    'backups_path' => env('LIFNA_BACKUPS_PATH') ?: storage_path('app/backups'),
    'exports_path' => env('LIFNA_EXPORTS_PATH') ?: storage_path('app/exports'),
    'git_repo_path' => env('LIFNA_GIT_REPO_PATH') ?: storage_path('app/repos'),
    'provisioning_driver' => env('LIFNA_PROVISIONING_DRIVER', 'mock'),

    'github' => [
        'client_id' => env('LIFNA_GITHUB_CLIENT_ID'),
        'client_secret' => env('LIFNA_GITHUB_CLIENT_SECRET'),
        'redirect_url' => env('LIFNA_GITHUB_REDIRECT_URL'),
        'scope' => env('LIFNA_GITHUB_SCOPE', 'repo admin:repo_hook read:user user:email'),
        'webhook_secret' => env('LIFNA_GITHUB_WEBHOOK_SECRET'),
        // GitHub App: when set, sites use one-hour tokens scoped to their own
        // repository instead of the customer's account-wide OAuth token.
        'app_id' => env('LIFNA_GITHUB_APP_ID'),
        'app_slug' => env('LIFNA_GITHUB_APP_SLUG'),
        'app_private_key_path' => env('LIFNA_GITHUB_APP_PRIVATE_KEY_PATH'),
        'app_private_key_base64' => env('LIFNA_GITHUB_APP_PRIVATE_KEY_BASE64'),
        // Comment on pull requests and set a commit status as their test environment builds.
        'preview_status' => (bool) env('LIFNA_GITHUB_PREVIEW_STATUS', true),
    ],

    'bunny' => [
        'enabled' => (bool) env('LIFNA_BUNNY_ENABLED', false),
        'api_key' => env('LIFNA_BUNNY_API_KEY'),
        'base_url' => env('LIFNA_BUNNY_BASE_URL', 'https://api.bunny.net'),
        'logging_url' => env('LIFNA_BUNNY_LOGGING_URL', 'https://logging.bunnycdn.com'),
        'zone_prefix' => env('LIFNA_BUNNY_ZONE_PREFIX', 'lifna'),
        'hostname_suffix' => env('LIFNA_BUNNY_HOSTNAME_SUFFIX', 'b-cdn.net'),
        'timeout' => (int) env('LIFNA_BUNNY_TIMEOUT', 15),
        'included_bandwidth_gb' => (int) env('LIFNA_BUNNY_INCLUDED_BANDWIDTH_GB', 100),
        'overage_price_pence_per_gb' => (int) env('LIFNA_BUNNY_OVERAGE_PRICE_PENCE_PER_GB', 5),
        'overage_stripe_price_id' => env('LIFNA_BUNNY_OVERAGE_STRIPE_PRICE_ID'),
        // Seconds Drupal lets Bunny (and browsers) cache anonymous pages. 0 keeps pages uncached.
        'page_max_age' => (int) env('LIFNA_BUNNY_PAGE_MAX_AGE', 3600),
        'origin_shield_zone' => env('LIFNA_BUNNY_ORIGIN_SHIELD_ZONE', 'FR'),
    ],

    // Real provisioning (Docker)
    'docker' => [
        // false on hosts with no Docker daemon (Laravel Cloud): every local docker call then refuses.
        'enabled' => (bool) env('LIFNA_LOCAL_DOCKER', true),
        'network' => env('LIFNA_DOCKER_NETWORK', 'lifna-net'),
        // Per tenant web and worker container on a shared host, so one site cannot starve the rest.
        'environment_memory' => env('LIFNA_DOCKER_ENVIRONMENT_MEMORY', '2g'),
        'environment_pids' => (int) env('LIFNA_DOCKER_ENVIRONMENT_PIDS', 2048),
        'runner_image' => env('LIFNA_RUNNER_IMAGE', 'ghcr.io/lifnaio/drupal-runner:1.0'),
        'runner_images' => [
            '8.3' => env('LIFNA_RUNNER_IMAGE_8_3', 'ghcr.io/lifnaio/drupal-runner:8.3'),
            '8.4' => env('LIFNA_RUNNER_IMAGE_8_4', 'ghcr.io/lifnaio/drupal-runner:8.4'),
            '8.5' => env('LIFNA_RUNNER_IMAGE_8_5', 'ghcr.io/lifnaio/drupal-runner:8.5'),
        ],
        // Pin ghcr.io runner tags to the digest they point at when sending them to Pods, so a
        // freshly published runner reaches them without editing the image variables above.
        'resolve_runner_digests' => (bool) env('LIFNA_RUNNER_RESOLVE_DIGESTS', true),
        // Nightly: recreate environments on an older runner, test environments first. The canary (site/env) is optional.
        'runner_auto_rollout' => (bool) env('LIFNA_RUNNER_AUTO_ROLLOUT', true),
        'runner_rollout_canary' => (string) env('LIFNA_RUNNER_ROLLOUT_CANARY', ''),
        'runner_rollout_at' => env('LIFNA_RUNNER_ROLLOUT_AT', '03:30'),
        // Patched PHP releases a runner update must reach, e.g. "8.3.31 8.4.20". A digest proves
        // which image a Pod runs, not that it carries the fix; empty checks only the PHP minor.
        'runner_minimum_php' => (string) env('LIFNA_RUNNER_MINIMUM_PHP', ''),
        // A production environment's runner is only replaced with a completed backup this recent. 0 turns the check off.
        'runner_refresh_backup_hours' => (int) env('LIFNA_RUNNER_REFRESH_BACKUP_HOURS', 24),
        'binary' => env('LIFNA_DOCKER_BIN', 'docker'),
    ],
    'local_port' => (int) env('LIFNA_LOCAL_PORT', 8080),
    'platform_ip' => env('LIFNA_PLATFORM_IP'),

    'usage_limits' => [
        'visits' => 20000,
        'bandwidth_mb' => 102400,
        'preview_envs' => 5,
    ],

    // Storage upsell. Each block = 10 GB extra disk (db + files combined).
    // The Stripe price ID below is a metered/recurring item Cashier swaps quantities on.
    'storage' => [
        'included_mb' => (int) env('LIFNA_STORAGE_INCLUDED_MB', 5120),          // base db + files allowance
        'block_mb' => (int) env('LIFNA_STORAGE_BLOCK_MB', 10240),               // 10 GB per addon block
        'block_price_pence' => (int) env('LIFNA_STORAGE_BLOCK_PRICE', 500),     // £5 per block
        'stripe_price_id' => env('LIFNA_STORAGE_STRIPE_PRICE_ID'),              // TODO: create in Stripe dashboard
        'soft_warn_at' => 0.80,
        'hard_block_at' => 1.10,
    ],

    // Visitor upsell, mirrors storage: each block raises the monthly visitor
    // allowance on top of usage_limits.visits.
    'visitors' => [
        'block_size' => (int) env('LIFNA_VISITOR_BLOCK_SIZE', 10000),
        'block_price_pence' => (int) env('LIFNA_VISITOR_BLOCK_PRICE', 500),
        'stripe_price_id' => env('LIFNA_VISITOR_STRIPE_PRICE_ID'),
    ],

    'redis' => [
        'image' => env('LIFNA_REDIS_IMAGE', 'valkey/valkey:9-alpine'),
    ],
    'mariadb' => [
        'image' => env('LIFNA_MARIADB_IMAGE', 'mariadb:11'),
    ],
    // Security page checks beyond composer audit: npm/Yarn advisories and runtime end-of-life dates.
    'dependency_checks' => [
        'npm_audit_url' => env('LIFNA_NPM_AUDIT_URL', 'https://registry.npmjs.org/-/npm/v1/security/advisories/bulk'),
        'npm_registry_url' => env('LIFNA_NPM_REGISTRY_URL', 'https://registry.npmjs.org'),
        'eol_api_url' => env('LIFNA_EOL_API_URL', 'https://endoflife.date/api/v1'),
        'eol_warning_days' => (int) env('LIFNA_EOL_WARNING_DAYS', 180),
    ],
    // Optional per-environment search sidecar. Pinned to an exact release: a minor
    // Meilisearch upgrade can need a dump/import of the index, so bumps are deliberate.
    'meilisearch' => [
        'image' => env('LIFNA_MEILISEARCH_IMAGE', 'getmeili/meilisearch:v1.60.1'),
        // At 512m it was killed while indexing 5,000 pages; at 1g it indexed 50,000, peaking at 940 MB.
        'memory' => env('LIFNA_MEILISEARCH_MEMORY', '1g'),
        'max_indexing_memory' => env('LIFNA_MEILISEARCH_MAX_INDEXING_MEMORY', '256Mb'),
        // Paid add-on, one flat monthly price per site. Only sites on a paid plan can turn it on.
        'price_pence' => (int) env('LIFNA_MEILISEARCH_PRICE', 1000),
        'stripe_price_id' => env('LIFNA_MEILISEARCH_STRIPE_PRICE_ID'),
    ],
    // Optional per-environment message broker for Drupal queues. Pinned to a minor release:
    // RabbitMQ only supports upgrading one minor at a time, so bumps are deliberate.
    'rabbitmq' => [
        'image' => env('LIFNA_RABBITMQ_IMAGE', 'rabbitmq:4.4-alpine'),
        'memory' => env('LIFNA_RABBITMQ_MEMORY', '512m'),
        // Paid add-on, one flat monthly price per site. Only sites on a paid plan can turn it on.
        'price_pence' => (int) env('LIFNA_RABBITMQ_PRICE', 1000),
        'stripe_price_id' => env('LIFNA_RABBITMQ_STRIPE_PRICE_ID'),
    ],

    // Platform email relay — built-in SMTP so Drupal sites can send email out of the box.
    // Customers can override per-site with their own SMTP if they prefer.
    'platform_smtp' => [
        'host' => env('LIFNA_SMTP_HOST', 'smtp.resend.com'),
        // 2587 is Resend's STARTTLS port that hosts such as DigitalOcean don't block, unlike 587.
        'port' => (int) env('LIFNA_SMTP_PORT', 2587),
        'username' => env('LIFNA_SMTP_USERNAME', 'resend'),
        // RESEND_API_KEY is what Laravel Cloud's Resend integration injects.
        'password' => env('LIFNA_SMTP_PASSWORD') ?: env('RESEND_API_KEY') ?: env('MAIL_PASSWORD'),
        'encryption' => env('LIFNA_SMTP_ENCRYPTION', 'tls'),
        'from_address' => env('LIFNA_SMTP_FROM', 'noreply@lifna.io'),
        'from_name' => env('LIFNA_SMTP_FROM_NAME', 'Lifna'),
        'monthly_quota' => (int) env('LIFNA_SMTP_QUOTA', 5000),                 // emails/month included
    ],

    'resend' => [
        'api_key' => env('LIFNA_RESEND_API_KEY') ?: env('RESEND_API_KEY') ?: env('LIFNA_SMTP_PASSWORD') ?: env('MAIL_PASSWORD'),
        'base_url' => env('LIFNA_RESEND_BASE_URL', 'https://api.resend.com'),
        'region' => env('LIFNA_RESEND_REGION', 'eu-west-1'),
    ],

    'warning_threshold' => 0.80,
    'overlimit_threshold' => 1.00,

    'backup_retention_days' => (int) env('LIFNA_BACKUP_RETENTION_DAYS', 5),
    'backup' => [
        // Keep disabled until the production recovery runbook has been reviewed.
        'enabled' => (bool) env('LIFNA_BACKUPS_ENABLED', false),
        'pruning_enabled' => (bool) env('LIFNA_BACKUP_PRUNING_ENABLED', false),
        'encryption_key' => env('LIFNA_BACKUP_ENCRYPTION_KEY'),
        'control_plane_dump_binary' => env('LIFNA_CONTROL_PLANE_DUMP_BINARY', 'mariadb-dump'),
        'control_plane_timeout_seconds' => (int) env('LIFNA_CONTROL_PLANE_DUMP_TIMEOUT', 1800),
        'control_plane_connection' => env('LIFNA_CONTROL_PLANE_CONNECTION', env('DB_CONNECTION', 'mysql')),
        'retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 3],
    ],
    'backup_offsite' => [
        'disk' => env('LIFNA_BACKUP_OFFSITE_DISK'),
        'prefix' => env('LIFNA_BACKUP_OFFSITE_PREFIX', 'lifna-backups'),
    ],
    // Written by the production deploy from the GitHub Release tag; empty in dev.
    'app_version' => env('LIFNA_APP_VERSION'),
    'app_version_url' => env('LIFNA_APP_VERSION_URL'),
    // With no version set, the release is the one whose tag points at this commit.
    'app_commit' => App\Services\Feedback\BuildCommit::read(dirname(__DIR__)),

    // Build-once, deploy-many release artifacts. Off until the artifact deploy path is verified.
    'releases' => [
        'enabled' => (bool) env('LIFNA_ARTIFACT_DEPLOYS', false),
        'disk' => env('LIFNA_RELEASES_DISK', 'releases'),
        'prefix' => env('LIFNA_RELEASES_PREFIX', 'releases'),
        // Base64 Ed25519 secret key (64 bytes). Generate with `artisan lifna:release-signing-key`.
        'signing_key' => env('LIFNA_RELEASE_SIGNING_KEY'),
        // Retired public keys that may still verify older releases: "id:base64,id:base64".
        'previous_public_keys' => env('LIFNA_RELEASE_PREVIOUS_PUBLIC_KEYS', ''),
        'keep_per_site' => (int) env('LIFNA_RELEASES_KEEP_PER_SITE', 5),
        'max_artifact_bytes' => (int) env('LIFNA_RELEASES_MAX_ARTIFACT_BYTES', 1024 * 1024 * 1024),
        // Third-party code is too large and too full of test fixtures to content-scan usefully.
        'content_scan_skip' => ['vendor/', 'web/core/', 'core/', 'web/modules/contrib/', 'web/themes/contrib/', 'web/profiles/contrib/', 'web/libraries/', 'node_modules/'],
        'content_scan_max_bytes' => 2 * 1024 * 1024,
        // Isolated build containers. Off lifna-net, no Docker socket, capped resources.
        'build' => [
            'network' => env('LIFNA_RELEASE_BUILD_NETWORK', 'bridge'),
            'cpus' => env('LIFNA_RELEASE_BUILD_CPUS', '2'),
            'memory' => env('LIFNA_RELEASE_BUILD_MEMORY', '2g'),
            'pids' => (int) env('LIFNA_RELEASE_BUILD_PIDS', 1024),
            'timeout_seconds' => (int) env('LIFNA_RELEASE_BUILD_TIMEOUT', 1200),
            'stale_minutes' => (int) env('LIFNA_RELEASE_BUILD_STALE_MINUTES', 30),
            'workspace_path' => env('LIFNA_RELEASE_BUILD_WORKSPACE_PATH') ?: storage_path('app/release-builds/exports'),
        ],
    ],
    // Lifna Pod agent protocol (v1). Off until a Pod agent exists to talk to.
    'pod' => [
        'enabled' => (bool) env('LIFNA_POD_ENABLED', false),
        'enrolment_token_ttl_minutes' => (int) env('LIFNA_POD_ENROLMENT_TTL_MINUTES', 15),
        'clock_skew_seconds' => (int) env('LIFNA_POD_CLOCK_SKEW_SECONDS', 60),
        'nonce_ttl_seconds' => (int) env('LIFNA_POD_NONCE_TTL_SECONDS', 300),
        'heartbeat_interval_seconds' => (int) env('LIFNA_POD_HEARTBEAT_INTERVAL_SECONDS', 30),
        'degraded_after_missed' => 3,
        'offline_after_missed' => 10,
        // URL new Pods enrol with; defaults to APP_URL. Must be https outside localhost.
        'core_url' => env('LIFNA_POD_CORE_URL', env('APP_URL')),
        // lifna-pod release tag (e.g. v0.1.0) that provider-created Pods install; "latest" follows the newest published release.
        'agent_version' => env('LIFNA_POD_AGENT_VERSION', 'latest'),
        // Oldest agent this Core works with: v0.3.3 added environment.refresh-runner@1 for runner rollouts,
        // and v0.3.5 fixed a database check that failed backups of healthy sites.
        // A LIFNA_POD_AGENT_VERSION pinned below it is raised to it, so a stale pin can't strand Pods.
        'agent_minimum_version' => 'v0.3.5',
        // Upgrade running Pods to agent_version by themselves (they roll back if the new agent can't check in).
        'auto_upgrade' => (bool) env('LIFNA_POD_AUTO_UPGRADE', true),
        // Where new Pods download the agent from; Lifna checks the version is published there before creating one.
        'agent_release_url' => env('LIFNA_POD_AGENT_RELEASE_URL', 'https://github.com/lifnaio/lifna-pod/releases'),
        // Base64 Ed25519 secret key that signs every job sent to a Pod. Generate with `artisan lifna:pod-job-key`.
        'job_signing_key' => env('LIFNA_POD_JOB_SIGNING_KEY'),
        'job_lease_seconds' => (int) env('LIFNA_POD_JOB_LEASE_SECONDS', 120),
        'job_poll_seconds' => (int) env('LIFNA_POD_JOB_POLL_SECONDS', 5),
        // Pods serve environments publicly through their own Traefik once an ACME email is set.
        'router_image' => env('LIFNA_POD_ROUTER_IMAGE', 'traefik:v3.6'),
        'acme_email' => env('LIFNA_POD_ACME_EMAIL'),
        // Who may reach Pods on SSH through the provider firewall Lifna creates; comma-separated CIDRs.
        // Applied to the existing firewall the next time Lifna creates a server.
        'ssh_sources' => env('LIFNA_POD_SSH_SOURCES', '0.0.0.0/0,::/0'),
        // Memory cap for each environment container (e.g. 2g), so one site can't starve the others on a Pod. Empty for none.
        // Live sites get more than this when everything on the Pod still fits in its memory (EnvironmentMemoryService).
        'environment_memory' => env('LIFNA_POD_ENVIRONMENT_MEMORY', '2g'),
        // Admins (and whoever owns a dedicated server) are emailed when a Pod goes offline or passes these.
        'alert_disk_percent' => (int) env('LIFNA_POD_ALERT_DISK_PERCENT', 85),
        'alert_memory_percent' => (int) env('LIFNA_POD_ALERT_MEMORY_PERCENT', 90),
        // "bunny" makes Lifna add each environment's hostname to Bunny DNS, pointing at its Pod, and remove it again.
        // Uses LIFNA_BUNNY_API_KEY; the domain's zone must be hosted in Bunny DNS.
        'dns' => env('LIFNA_POD_DNS', 'none'),
        // Domain for sites that run on Pods, e.g. lifna.site, so they can move off LIFNA_DOMAIN while older
        // hosts keep it. Empty means Pod sites use LIFNA_DOMAIN too.
        'domain' => env('LIFNA_POD_DOMAIN'),
        'dns_ttl' => (int) env('LIFNA_POD_DNS_TTL', 300),
    ],

    // Queues served by the worker that runs site operations, so a queued operation can say what it waits behind.
    // Match the --queue list of that worker; leave out queues that have a worker of their own.
    'worker_queues' => env('LIFNA_WORKER_QUEUES', 'provisioning,deployments,builds,security-updates,backups,usage,deletions,default'),

    // Hetzner Cloud: Lifna-run Pod servers created through the API and joined by cloud-init.
    'hetzner' => [
        'api_token' => env('LIFNA_HETZNER_API_TOKEN'),
        'api_url' => env('LIFNA_HETZNER_API_URL', 'https://api.hetzner.cloud/v1'),
        'default_server_type' => env('LIFNA_HETZNER_SERVER_TYPE', 'cx33'),
        'default_location' => env('LIFNA_HETZNER_LOCATION', 'fsn1'),
        'image' => env('LIFNA_HETZNER_IMAGE', 'ubuntu-24.04'),
        // Optional extra SSH keys (names already in the Hetzner project). Lifna adds its own key itself.
        'ssh_keys' => env('LIFNA_HETZNER_SSH_KEYS', ''),
    ],
    // DigitalOcean: Lifna-run Pod droplets created through the API and joined by cloud-init.
    'digitalocean' => [
        'api_token' => env('LIFNA_DIGITALOCEAN_API_TOKEN'),
        'api_url' => env('LIFNA_DIGITALOCEAN_API_URL', 'https://api.digitalocean.com/v2'),
        'default_size' => env('LIFNA_DIGITALOCEAN_SIZE', 's-4vcpu-8gb'),
        'default_region' => env('LIFNA_DIGITALOCEAN_REGION', 'lon1'),
        'image' => env('LIFNA_DIGITALOCEAN_IMAGE', 'ubuntu-24-04-x64'),
        // Optional extra SSH keys (ids or fingerprints in the DigitalOcean team). Lifna adds its own key itself.
        'ssh_keys' => env('LIFNA_DIGITALOCEAN_SSH_KEYS', ''),
    ],
    // OVHcloud Public Cloud: Lifna-run Pod instances created through the API and joined by cloud-init. Sign-in is a service
    // account (OAuth2) that an IAM policy lets manage one Public Cloud project.
    'ovhcloud' => [
        'client_id' => env('LIFNA_OVHCLOUD_CLIENT_ID'),
        'client_secret' => env('LIFNA_OVHCLOUD_CLIENT_SECRET'),
        'project_id' => env('LIFNA_OVHCLOUD_PROJECT_ID'),
        'api_url' => env('LIFNA_OVHCLOUD_API_URL', 'https://api.eu.ovhcloud.com'),
        'token_url' => env('LIFNA_OVHCLOUD_TOKEN_URL', 'https://auth.eu.ovhcloud.com/oauth2/token'),
        // The country the OVHcloud account is in, which sets its price list and currency.
        'subsidiary' => env('LIFNA_OVHCLOUD_SUBSIDIARY', 'GB'),
        'default_size' => env('LIFNA_OVHCLOUD_SIZE', 'b3-8'),
        'default_region' => env('LIFNA_OVHCLOUD_REGION', 'UK1'),
        'image' => env('LIFNA_OVHCLOUD_IMAGE', 'Ubuntu 24.04'),
        // Charged apart from the hourly price, a GB a month before VAT, in the account's currency: the local disk of the
        // b3 and c3 sizes, and the space backups take up. From ovhcloud.com/en-gb/public-cloud/prices, December 2026.
        'disk_gb_monthly' => (float) env('LIFNA_OVHCLOUD_DISK_GB_MONTHLY', 0.0916),
        'backup_gb_monthly' => (float) env('LIFNA_OVHCLOUD_BACKUP_GB_MONTHLY', 0.0081),
    ],
    // Daily ECB reference rates for pricing provider servers in pounds; empty uses the fixed rates below.
    'exchange_rates_url' => env('LIFNA_EXCHANGE_RATES_URL', 'https://api.frankfurter.dev/v1'),
    // Servers Lifna rents from a provider and runs for one customer. The customer pays the provider's
    // monthly price at cost, converted to pounds, plus the management fee in server_billing.
    'dedicated' => [
        // Where customers may put a new server. Add 'digitalocean', 'ovhcloud', or 'manual' for a server they connect themselves, to
        // offer it again; the public pages name Hetzner only and need the same change. Admins and existing servers are
        // not limited by this.
        'customer_providers' => ['hetzner'],
        // Fallback rates, used only when LIFNA_EXCHANGE_RATES_URL can't be reached.
        'eur_to_gbp' => (float) env('LIFNA_DEDICATED_EUR_TO_GBP', 0.86),
        'usd_to_gbp' => (float) env('LIFNA_DEDICATED_USD_TO_GBP', 0.79),
        // Every server Lifna creates gets the provider's daily whole-server backups, and every price
        // shown includes them: Hetzner charges 20% of the server price, DigitalOcean daily backups 30%. OVHcloud
        // charges for the space they use instead (backup_gb_monthly above).
        'provider_backups' => (bool) env('LIFNA_PROVIDER_BACKUPS', true),
        'backup_surcharge_percent' => ['hetzner' => 20, 'digitalocean' => 30],
        // The providers add UK VAT to their list prices. Lifna passes it on while it can't reclaim it; 0 once it is VAT
        // registered.
        'provider_vat_percent' => (float) env('LIFNA_PROVIDER_VAT_PERCENT', 20),
        // Hetzner bills a server's IPv4 address on its own, in euros before VAT, and OVHcloud in the account's currency.
        // DigitalOcean includes it.
        'ipv4_monthly' => ['hetzner' => (float) env('LIFNA_HETZNER_IPV4_MONTHLY_EUR', 0.50), 'ovhcloud' => (float) env('LIFNA_OVHCLOUD_IPV4_MONTHLY', 1.70)],
        // Orders from a workspace with a plan, or a trial with a card on file, are created without an admin while all its
        // servers together cost no more than this a month. 0 means an admin confirms every order.
        'auto_create_limit_pence' => (int) env('LIFNA_SERVER_AUTO_CREATE_LIMIT_PENCE', 0),
    ],
    // Dedicated server billing: a management fee of a share of the server's cost with a floor, and an
    // optional 24/7 cover add-on priced at the support partner's cost plus a margin. Customers can have
    // negotiated percentages and minimums on their account; these are the defaults.
    'server_billing' => [
        'management_percent' => (float) env('LIFNA_MANAGEMENT_FEE_PERCENT', 15),
        'management_minimum_pence' => (int) env('LIFNA_MANAGEMENT_FEE_MINIMUM_PENCE', 2500),
        // Off until a support partner provides it: nobody can turn cover on, and servers that still have it aren't charged.
        // Turning this on charges those servers again for the whole month, so clear any listed on the admin Revenue page first.
        'cover_offered' => (bool) env('LIFNA_COVER_OFFERED', false),
        'cover_margin_percent' => (float) env('LIFNA_COVER_MARGIN_PERCENT', 40),
        'cover_partner_cost_pence' => (int) env('LIFNA_COVER_PARTNER_COST_PENCE', 5000),
        'vat_percent' => (float) env('LIFNA_VAT_PERCENT', 20),
    ],
    // Resizing Lifna-run servers. Auto resize only ever goes up, one size at a time, in the hour the
    // customer picked, and only when a day of heartbeats shows the server is short of memory or CPU.
    'autoscale' => [
        'memory_percent' => (int) env('LIFNA_AUTOSCALE_MEMORY_PERCENT', 85),
        'cpu_percent' => (int) env('LIFNA_AUTOSCALE_CPU_PERCENT', 80),
        'usage_retention_days' => (int) env('LIFNA_POD_USAGE_RETENTION_DAYS', 30),
    ],
    'export_expiry_hours' => (int) env('LIFNA_EXPORT_EXPIRY_HOURS', 168),
    'deletion_retention_days' => (int) env('LIFNA_DELETION_RETENTION_DAYS', 30),

    // Default Drupal DB sanitize ruleset, applied when copying prod → non-prod.
    // Each rule is a single SQL statement, run via `drush sql:cli` inside the container.
    // Tables that may not exist (modules off / older Drupal) are wrapped — the runner
    // tolerates "no such table" errors per-statement so a missing module doesn't abort the run.
    // Per-site overrides live in sites.sanitize_overrides JSON:
    //   { "disable": ["sanitize_user_emails"], "extra": [{"name": "scrub_x", "sql": "..."}] }
    'sanitize' => [
        'rules' => [
            [
                'name' => 'sanitize_user_emails',
                'sql' => "UPDATE users_field_data SET mail = CONCAT('user', uid, '@example.invalid'), init = CONCAT('user', uid, '@example.invalid') WHERE uid > 0",
            ],
            [
                'name' => 'reset_user_passwords',
                'sql' => "UPDATE users_field_data SET pass = '' WHERE uid > 0",
            ],
            [
                'name' => 'truncate_sessions',
                'sql' => 'DELETE FROM sessions',
            ],
            [
                'name' => 'truncate_watchdog',
                'sql' => 'DELETE FROM watchdog',
            ],
            [
                'name' => 'truncate_webform_submissions',
                'sql' => 'DELETE FROM webform_submission_data',
            ],
            [
                'name' => 'truncate_webform_submission_index',
                'sql' => 'DELETE FROM webform_submission',
            ],
            [
                'name' => 'truncate_contact_messages',
                'sql' => 'DELETE FROM contact_message',
            ],
        ],
        // drush cache:rebuild runs after the SQL rules to clear cache_* tables the
        // Drupal-native way, avoiding fragile per-table SQL across DB backends.
        'rebuild_caches' => true,
    ],

    // Browser-based shell into a tenant container, brokered by a small Node service.
    // Auth: short-lived HMAC token (5 min) issued by Laravel, validated by broker.
    // Webhook: broker POSTs session events back to Laravel, HMAC-signed.
    'shell' => [
        'broker_ws_url' => env('LIFNA_SHELL_WS_URL', preg_replace('/^http/', 'ws', rtrim((string) env('APP_URL', 'http://localhost'), '/')) . '/shell'),
        'token_secret' => env('LIFNA_SHELL_TOKEN_SECRET'),
        'webhook_secret' => env('LIFNA_SHELL_WEBHOOK_SECRET'),
        'session_ttl_seconds' => (int) env('LIFNA_SHELL_SESSION_TTL', 300),
        'idle_timeout_seconds' => (int) env('LIFNA_SHELL_IDLE_TIMEOUT', 900),
    ],

    // The `lifna` command-line client (github.com/Lifnaio/lifna-cli). It signs in
    // with a browser-approved device code and talks to /api/cli/v1.
    'cli' => [
        'token_ttl_days' => (int) env('LIFNA_CLI_TOKEN_TTL_DAYS', 90),
        'min_version' => env('LIFNA_CLI_MIN_VERSION', '0.1.0'),
    ],

    // Remote MCP endpoint (/api/mcp) for AI assistants, authorised with OAuth 2.1 + PKCE.
    'mcp' => [
        'enabled' => (bool) env('LIFNA_MCP_ENABLED', true),
        'access_token_ttl_minutes' => (int) env('LIFNA_MCP_ACCESS_TOKEN_TTL_MINUTES', 60),
        'refresh_token_ttl_days' => (int) env('LIFNA_MCP_REFRESH_TOKEN_TTL_DAYS', 30),
        'reads_per_minute' => (int) env('LIFNA_MCP_READS_PER_MINUTE', 60),
        'writes_per_minute' => (int) env('LIFNA_MCP_WRITES_PER_MINUTE', 10),
    ],

    // Web Push (docs/PUSH-NOTIFICATIONS.md). Without all three VAPID values push is off; the count on an installed app's icon still works.
    'push' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        // An https: or mailto: address a push service can use to reach whoever runs this installation.
        'subject' => env('VAPID_SUBJECT') ?: env('APP_URL'),
        // Browsers hand us these addresses and we call them, so nothing else is accepted.
        'hosts' => ['fcm.googleapis.com', '*.push.apple.com', '*.notify.windows.com', '*.push.services.mozilla.com'],
    ],

    // Demonstration data and mock integrations for preview installs (Laravel Cloud PR previews).
    // Never active when APP_ENV is production, whatever these say.
    'demo' => [
        'enabled' => (bool) env('LIFNA_DEMO_ENABLED', false),
        // Shared password for the demo accounts (16+ characters). Blank: each account gets a random one, printed once by lifna:demo:seed.
        'password' => env('LIFNA_DEMO_PASSWORD'),
        'email_domain' => env('LIFNA_DEMO_EMAIL_DOMAIN', 'demo.lifna.test'),
        // Public sign-up stays closed on a demo install unless this is on, for testing the sign-up journey itself.
        'registration' => (bool) env('LIFNA_DEMO_REGISTRATION', false),
        // Testers switch between accounts all day, so the authenticator requirement is off on a demo install unless this is on.
        'two_factor' => (bool) env('LIFNA_DEMO_TWO_FACTOR', false),
    ],
];
