@php
    // Prices and limits come from config/lifna.php: the same values billing uses.
    $price = '£' . number_format(config('lifna.base_price_pence') / 100);
    $trialDays = config('lifna.free_trial_days');
    $previewEnvs = config('lifna.max_preview_environments');
    $phpVersions = implode(', ', config('lifna.supported_php_versions'));
    $managementPercent = rtrim(rtrim(number_format(config('lifna.server_billing.management_percent'), 1), '0'), '.');
    $managementMinimum = '£' . number_format(config('lifna.server_billing.management_minimum_pence') / 100);

    $nav = [
        ['Migrate', route('migrate'), false],
        ['Features', '#features', false],
        ['Security', 'https://lifna.io/security-updates/', false],
        ['Pricing', route('pricing'), false],
        ['Agencies', '#agencies', false],
        ['Docs', route('docs.index'), false],
    ];

    $migrate = [
        'product' => 'Cloud',
        'context' => 'acme-website',
        'title' => 'Move an existing Drupal site',
        'steps' => [
            [
                'tab' => 'Connect the repository',
                'badge' => 'Importing',
                'tone' => 'progress',
                'lead' => 'Import from GitHub. Cloud clones the repository and runs composer install.',
                'rows' => [
                    ['ok', 'Repository', 'acme/website · main', 'Live'],
                    ['ok', 'Build', 'composer install · 42 s', 'Done'],
                    ['waiting', 'Database', 'empty', 'Next'],
                ],
            ],
            [
                'tab' => 'Bring the data',
                'badge' => 'Syncing',
                'tone' => 'progress',
                'lead' => 'Push the database and files from DDEV with the Lifna add-on.',
                'terminal' =>
                    "\$ ddev push lifna\nDatabase  acme.sql.gz    186 MB  done\nFiles     files.tar.gz   1.2 GB  done\ndrush updb, cim, cr              done",
            ],
            [
                'tab' => 'Check on a preview',
                'badge' => 'Preview ready',
                'tone' => 'ok',
                'lead' => 'Try it on a test environment with the same code, data and settings.',
                'rows' => [
                    ['ok', 'Develop', 'develop.acme-website.lifna.site', 'Live'],
                    ['ok', 'Health', 'HTTP 200 · Drupal bootstrapped', 'OK'],
                    ['progress', 'Preview', 'feature/new-header', 'Building'],
                ],
            ],
            [
                'tab' => 'Go live when ready',
                'badge' => 'Waiting for you',
                'tone' => 'waiting',
                'lead' => 'Add the domain and deploy. Production waits for a person, with a backup first.',
                'rows' => [
                    ['ok', 'Domain', 'www.acme.example · HTTPS issued', 'Ready'],
                    ['ok', 'Backup', 'taken and verified', 'Done'],
                    ['waiting', 'Production', 'main · a41c9e2', 'Waiting'],
                ],
            ],
        ],
    ];

    // Today a security update merges on GitHub by itself when CI passes, configuration is unchanged and no
    // major version moves (PreparePilotSecurityUpdateJob::ready). The copy says so until opt-in merging ships.
    $security = [
        'product' => 'Cloud',
        'context' => 'acme-website · 03:00',
        'title' => 'Nightly security maintenance',
        'steps' => [
            [
                'tab' => 'Audit every night',
                'badge' => 'Advisory found',
                'tone' => 'bad',
                'lead' => 'At 03:00 Cloud runs composer audit on the production code.',
                'rows' => [['bad', 'drupal/core', 'demo advisory · moderately critical', 'Open']],
            ],
            [
                'tab' => 'Prepare the update',
                'badge' => 'Updating',
                'tone' => 'progress',
                'lead' => 'One branch and one environment per advisory. Only the affected package moves.',
                'rows' => [
                    ['ok', 'branch', 'pilot/security/drupal-core-demo'],
                    ['ok', 'env', 'security-412 · copy of production'],
                    ['ok', 'drush updb', 'no pending updates'],
                ],
            ],
            [
                'tab' => 'Run your checks',
                'badge' => 'Checks passing',
                'tone' => 'ok',
                'lead' => 'Cloud boots Drupal, runs health checks, then waits for your CI on the pull request.',
                'rows' => [['ok', 'Health', 'HTTP 200', 'OK'], ['ok', 'GitHub CI', '4 checks', 'Passed']],
            ],
            [
                'tab' => 'Merge, or wait for you',
                'badge' => 'Ready for review',
                'tone' => 'waiting',
                'lead' =>
                    'Today Cloud merges on GitHub only when CI passes, configuration is unchanged and no major version moves. Anything else waits for a person. Approval by a person as the default is in development.',
                'rows' => [
                    ['ok', 'PR #118', 'checks passed, config unchanged', 'Ready'],
                    ['waiting', 'Opt-in auto-merge', 'person approves by default', 'In development'],
                ],
            ],
        ],
    ];

    $features = [
        [
            'title' => 'Preview environments',
            'text' => "Up to {$previewEnvs} per site, branched from their parent with the same code, data and settings.",
            'status' => 'available',
        ],
        [
            'title' => 'Approved deploys',
            'text' => 'Backup first, live build steps, and the last good code keeps running if a build fails.',
            'status' => 'available',
        ],
        ['title' => 'Nightly security updates', 'text' => 'One pull request per Composer advisory, tested on its own environment.', 'status' => 'available'],
        [
            'title' => 'Opt-in automatic merging',
            'text' => 'Approval by a person becomes the default; automatic merging is a setting you choose.',
            'status' => 'development',
        ],
        ['title' => 'Verified backups', 'text' => 'Nightly and before every deploy, off-site in the EU, one-click restore.', 'status' => 'available'],
        [
            'title' => 'Errors and response times',
            'text' => 'Radar groups PHP errors by cause, next to response times and Drupal logs.',
            'status' => 'available',
        ],
        ['title' => 'Workers and scheduled jobs', 'text' => 'Queue workers and cron, with nothing to install in Drupal.', 'status' => 'available'],
        ['title' => 'Performance add-ons', 'text' => 'Redis, Meilisearch and RabbitMQ when a site needs them.', 'status' => 'available'],
        [
            'title' => 'CLI, DDEV add-on and MCP server',
            'text' => 'Work with any environment from your terminal or AI assistant: brew install lifnaio/tap/lifna',
            'status' => 'available',
        ],
    ];

    // New Relic is switched off until per-account setup ships; both stay labelled Planned until then.
    $roadmap = [
        [
            'title' => 'New Relic',
            'text' =>
                'Connect your own New Relic account and the PHP agent turns on for every environment, with Drupal transaction traces, slow queries and hooks.',
            'status' => 'planned',
        ],
        [
            'title' => 'Blackfire',
            'text' => 'Profile a slow page from your browser or the Lifna CLI and see which function, query or service call costs the time.',
            'status' => 'planned',
        ],
    ];

    $hosting = [
        ['cells' => ['Managed: Shared', 'Most sites, on Lifna’s EU servers. We run everything.', "{$price} / site / month"], 'status' => 'available'],
        [
            'cells' => [
                'Managed: Dedicated',
                'A server at Hetzner or DigitalOcean, in the region you choose, for your sites only. We run everything.',
                "cost + {$managementPercent}%, min {$managementMinimum}",
            ],
            'status' => 'available',
        ],
        ['cells' => ['Managed: your server', 'A server you already pay for. We run the platform on it.', 'to be confirmed'], 'status' => 'development'],
        [
            'cells' => [
                'Self-hosted Lifna Core',
                'Agencies, hosts and teams who run the platform themselves: connect Lifna Pods, manage many sites and customers, single organisation or multi-tenant.',
                'free, open source',
            ],
            'status' => 'planned',
        ],
    ];

    $faq = [
        [
            'What does moving a site involve?',
            'Connect the repository, push the database and files with DDEV, check it on a test environment, then point your domain.',
        ],
        ['Which Drupal versions are supported?', "Composer-based Drupal, Drupal CMS and Commerce Kickstart on PHP {$phpVersions}."],
        [
            'Will security updates merge without me?',
            'Today, on GitHub, an update merges when your CI passes, configuration is unchanged and no major version moves. Otherwise it waits for you. Approval by a person as the default is in development.',
        ],
        ['Can I leave?', 'Yes. Export code, database and files at any time. It is plain Drupal.'],
    ];
@endphp
<x-marketing.layout product="Cloud" title="Drupal Hosting from {{ $price }}/month | Lifna Cloud"
    description="Managed Drupal hosting for developers and agencies. Git deploys, preview environments, nightly security updates and verified backups. {{ $trialDays }}-day free trial."
    :assets="['resources/css/app.css', 'resources/js/marketing.js']" :nav="$nav" :sign-in="route('login')" :cta="['Start free', route('register')]" :footer-links="[
        ['Privacy', route('privacy')],
        ['Terms', route('terms')],
        ['DPA', route('dpa')],
        ['Subprocessors', route('subprocessors')],
        ['Pilot', 'https://pilot.lifna.io'],
    ]" :schema="[
        '@type' => 'Service',
        'name' => 'Lifna Cloud',
        'serviceType' => 'Managed Drupal hosting',
        'areaServed' => ['United Kingdom', 'European Union'],
        'provider' => ['@type' => 'Organization', 'name' => 'Lifna', 'url' => 'https://lifna.io'],
        'url' => app(\App\Services\MarketingPages::class)->canonical('/'),
    ]">
    <x-marketing.hero eyebrow="Built only for Drupal · EU hosting as standard" title="Managed Drupal hosting that keeps itself up to date."
        lead="A preview for every branch, deploys that wait for your approval, nightly security updates and backups that are checked. Move an existing site or start a new one."
        note="{{ $price }} a site a month, with a {{ $trialDays }}-day free trial.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('migrate')">Move my Drupal site</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('register')">Create an account</x-lifna::button>
        </x-slot:actions>
        <div class="mt-14 grid gap-10 lg:grid-cols-[1.15fr_1fr] [&>*]:min-w-0">
            <x-marketing.walkthrough :w="$migrate" />
            <div class="divide-y divide-line border-y border-line">
                <div class="py-6">
                    <h2 class="text-base font-semibold">Move an existing Drupal site</h2>
                    <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm text-fg-muted">
                        <li>Import your repository from GitHub</li>
                        <li>Push the database and files with DDEV</li>
                        <li>Check everything on a test environment</li>
                        <li>Point your domain and deploy</li>
                    </ol>
                    <a href="{{ route('migrate') }}"
                        class="mt-3 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">Migration guide</a>
                </div>
                <div class="py-6">
                    <h2 class="text-base font-semibold">Start a new site</h2>
                    <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm text-fg-muted">
                        <li>Pick Drupal CMS, Commerce Kickstart or core</li>
                        <li>Finish in the Drupal installer</li>
                        <li>Build on previews, go live when ready</li>
                    </ol>
                    <a href="{{ route('register') }}"
                        class="mt-3 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">Create a site</a>
                </div>
            </div>
        </div>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="features" title="What every site gets">
        <x-marketing.features :items="$features" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="security" title="Security updates, with safeguards" alt>
        <div class="mt-8 grid items-start gap-10 lg:grid-cols-[1fr_1.15fr] [&>*]:min-w-0">
            <div>
                <p class="max-w-md text-base leading-relaxed text-fg-muted">Cloud audits every site each night and prepares each security update on its own
                    environment, with your CI and Drupal health checks.</p>
                <p class="mt-4 max-w-md text-base leading-relaxed text-fg-muted">Today it merges on GitHub only when checks pass, configuration is unchanged and
                    no major version moves. Approval by a person as the default is in development.</p>
                <p class="mt-4 max-w-md text-sm text-fg-subtle">With Lifna Pilot, updates that need code changes become planned fixes for your team to approve
                    (planned).</p>
                <a href="https://lifna.io/security-updates/"
                    class="mt-4 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">How security updates work</a>
            </div>
            <x-marketing.walkthrough :w="$security" flat />
        </div>
    </x-marketing.section>

    <x-marketing.section :n="3" id="hosting" title="Where your sites run"
        intro="Managed means Lifna runs the platform for you. Self-hosted means you install Lifna Core on your own infrastructure.">
        <x-marketing.table :cols="['Option', 'Who runs what', 'Price', 'Status']" :rows="$hosting" :mono="[2]" />
        <p class="mt-6 text-sm"><a href="https://lifna.io/managed-or-self-hosted/"
                class="underline decoration-line-strong underline-offset-4 hover:decoration-fg">Compare managed and self-hosted Lifna</a></p>
    </x-marketing.section>

    <x-marketing.section :n="4" id="roadmap" title="Coming next for performance" alt
        intro="Every site already gets response times, the slowest pages and PHP errors. Next, bring the profiling tools your team already uses.">
        <x-marketing.features :items="$roadmap" :columns="2" />
    </x-marketing.section>

    <section class="border-t border-line bg-canvas">
        <div class="mx-auto grid max-w-6xl gap-12 px-6 py-16 sm:py-20 md:grid-cols-2">
            <div id="agencies">
                <h2 class="text-2xl font-semibold tracking-tight">For agencies</h2>
                <p class="mt-3 max-w-md text-[15px] leading-relaxed text-fg-muted">Every client site in one team. Choose who can deploy, add your own margin per
                    site, and hand client tickets to Pilot. Running several client sites? Register interest and we will help you move them over.</p>
                <x-lifna::button variant="secondary" :href="route('interest.create')" class="mt-4">Register interest</x-lifna::button>
            </div>
            <div>
                <h2 class="text-2xl font-semibold tracking-tight">Open and portable</h2>
                <p class="mt-3 max-w-md text-[15px] leading-relaxed text-fg-muted">It is plain Drupal: export code, database and files at any time. The platform
                    code is public, and self-hosting Lifna Core is planned.</p>
                <a href="https://lifna.io/open-source/"
                    class="mt-3 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">Open source at Lifna</a>
            </div>
        </div>
    </section>

    <x-marketing.faq :items="$faq" />
    <x-marketing.hub-footer :groups="app(\App\Services\MarketingPages::class)->groups()" />
</x-marketing.layout>
