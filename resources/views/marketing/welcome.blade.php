@php
    $offer = app(\App\Services\MarketingOffer::class);
    $previewEnvs = config('lifna.max_preview_environments');
    $phpVersions = implode(', ', config('lifna.supported_php_versions'));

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
                'tab' => 'Check it at a temporary address',
                'badge' => 'Ready to check',
                'tone' => 'ok',
                'lead' => 'The site runs at a lifna.site address with your code, data and settings.',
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

    $features = [
        [
            'title' => 'Preview environments',
            'text' => "Give a branch its own working copy of the site. Up to {$previewEnvs} test and preview environments for each one.",
            'status' => 'available',
            'link' => ['How previews work', route('marketing.previews')],
        ],
        [
            'title' => 'Deploys that wait for you',
            'text' => 'Push to GitHub and Lifna builds it. Production is backed up first, and changes only when someone presses Deploy.',
            'status' => 'available',
        ],
        [
            'title' => 'Security updates, prepared',
            'text' => 'Each site is checked every night. When an advisory applies, a tested pull request is waiting for you.',
            'status' => 'available',
            'link' => ['See the merge rules', route('marketing.security')],
        ],
        [
            'title' => 'Backups you can restore',
            'text' => 'Taken every night and before production deploys, encrypted, checked and kept away from the server.',
            'status' => 'available',
        ],
        [
            'title' => 'Local development with DDEV',
            'text' => 'ddev pull lifna brings a site to your laptop. ddev push lifna sends it back.',
            'status' => 'available',
        ],
        ['title' => 'Errors and slow pages', 'text' => 'PHP errors grouped by cause, response times by page, and Drupal’s own logs.', 'status' => 'available'],
        ['title' => 'Workers and scheduled jobs', 'text' => 'Queue workers and cron, with nothing to install in Drupal.', 'status' => 'available'],
        [
            'logos' => ['redis', 'meilisearch', 'rabbitmq'],
            'title' => 'Redis, Meilisearch and RabbitMQ',
            'text' => 'Switch them on for the sites that need them.',
            'status' => 'available',
        ],
        ['title' => 'CLI and MCP server', 'text' => 'Work from your terminal or an AI assistant: brew install lifnaio/tap/lifna', 'status' => 'available'],
    ];

    $servers = [
        [
            'cells' => [
                'Run several sites on one server',
                'Each site gets its own containers, database and private network. They share the server’s memory, processor and disk.',
            ],
            'status' => 'available',
        ],
        [
            'cells' => [
                'Use more than one server',
                'Give a large site a server to itself and let smaller ones share. You choose the server when you create a site.',
            ],
            'status' => 'available',
        ],
        [
            'cells' => [
                'Put a new site on the quietest server',
                'Lifna selects the ready server with the fewest environments on it. You can pick a different one.',
            ],
            'status' => 'available',
        ],
        [
            'cells' => [
                'See when a server is filling up',
                'Its page shows processor, memory and disk use over the last day, and says when it needs more room.',
            ],
            'status' => 'available',
        ],
        [
            'cells' => [
                'Change a server’s size',
                'For servers Lifna created for you. The sites stay on it, and are offline for a few minutes while it restarts.',
            ],
            'status' => 'available',
        ],
        [
            'cells' => [
                'Let a server grow by itself',
                'Turn on auto resize and a server Lifna created moves up one size after a day short of memory or processor. You set the hour and the largest size.',
            ],
            'status' => 'available',
        ],
    ];

    // New Relic is switched off until per-account setup ships; both stay labelled Planned until then.
    $roadmap = [
        [
            'title' => 'Production and staging apart',
            'text' =>
                'Keep live sites on one server and their staging and preview environments on another. Today a site and all its environments share one server.',
            'status' => $offer->status('split_environments_across_servers'),
        ],
        [
            'title' => 'Move a site between your servers',
            'text' => 'Start the move yourself when a site outgrows its server or a new server has more room.',
            'status' => $offer->status('customer_moves_site'),
        ],
        [
            'title' => 'Balance sites across servers',
            'text' => 'With two or more production servers, have sites moved from the busy one to the quiet one.',
            'status' => $offer->status('server_balancing'),
        ],
        [
            'title' => 'Auto scaling',
            'text' => 'Add servers when traffic rises and remove them when it falls. Auto resize, which makes one server bigger, already works.',
            'status' => $offer->status('multi_server_scaling'),
        ],
        [
            'title' => 'MySQL and Redis servers',
            'text' => 'Give databases and caches a server of their own, away from the one serving pages.',
            'status' => $offer->status('dedicated_service_servers'),
        ],
        [
            'title' => 'Worker servers',
            'text' => 'Run queues and scheduled jobs on a separate server, so heavy jobs don’t slow down visitors.',
            'status' => $offer->status('dedicated_service_servers'),
        ],
        [
            'logos' => ['newrelic'],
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

    $running = [
        [
            'logos' => ['hetzner', 'digitalocean'],
            'cells' => ['A server Lifna creates for you', 'At Hetzner Cloud or DigitalOcean, in the region you choose, for your sites only'],
            'status' => $offer->status('lifna_created_server'),
        ],
        [
            'logos' => ['hetzner', 'digitalocean'],
            'cells' => ['Your own provider account', 'Lifna creates servers in your Hetzner or DigitalOcean account, and the provider bills you'],
            'status' => $offer->status('own_provider_account'),
        ],
        [
            'cells' => [
                'A server you create yourself',
                'A fresh Ubuntu 22.04 or 24.04 server at any provider. One command connects it, and you pay the provider directly',
            ],
            'status' => $offer->status('own_server'),
        ],
        ['logos' => ['aws', 'google-cloud'], 'cells' => ['AWS and Google Cloud', 'Servers in your own account'], 'status' => $offer->status('aws')],
        ['cells' => ['Lifna itself on your infrastructure', 'Run the whole platform without us'], 'status' => $offer->status('self_hosted_core')],
    ];

    $faq = [
        [
            'Is Lifna a hosting company?',
            'Not in the usual sense. We don’t sell space on our machines by the visit or the gigabyte. Lifna is the software that sets up and looks after Drupal on a cloud server chosen by you.',
        ],
        [
            'Can I run more than one site on a server?',
            'Yes. Put as many of your own sites on a server as it has room for. Each has its own containers, database and private network.',
        ],
        ['Which Drupal versions are supported?', "Composer-based Drupal, Drupal CMS and Commerce Kickstart on PHP {$phpVersions}."],
        [
            'Will Lifna change my live site without asking?',
            'By default production changes only when you deploy. A security update can merge into your repository by itself when your GitHub checks pass, unless you protect the branch with a required review.',
        ],
        ['Can I leave?', 'Yes. Export the code, database and files whenever you like. It is ordinary Drupal, so it runs anywhere Drupal does.'],
    ];
@endphp
<x-marketing.page current="welcome" title="Drupal Hosting on a Cloud Server of Your Own | Lifna Cloud"
    description="Deploy Drupal to a cloud server chosen by you. Lifna handles Git deploys, previews, backups and security updates for all your sites on it."
    :schema="[
        '@type' => 'Service',
        'name' => 'Lifna Cloud',
        'serviceType' => 'Drupal deployment and management',
        'provider' => ['@type' => 'Organization', 'name' => 'Lifna', 'url' => 'https://lifna.io'],
        'url' => app(\App\Services\MarketingPages::class)->canonical('/'),
    ]">
    <x-marketing.hero eyebrow="Drupal hosting on your terms" title="Drupal on your own cloud server, without the server work."
        lead="Choose a server and put your Drupal sites on it. Lifna deploys them from Git, backs them up and prepares their security updates. You decide what goes live."
        note="Connect a server you create yourself, or let Lifna create one at Hetzner or DigitalOcean.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('marketing.how-it-works')">See how it works</x-lifna::button>
        </x-slot:actions>
        <div class="mt-14 grid gap-10 lg:grid-cols-[1.15fr_1fr] [&>*]:min-w-0">
            <x-marketing.walkthrough :w="$migrate" />
            <div class="divide-y divide-line border-y border-line">
                <div class="py-6">
                    <h2 class="text-base font-semibold">Start a new site</h2>
                    <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm text-fg-muted">
                        <li>Pick Drupal CMS, Commerce Kickstart or Drupal core</li>
                        <li>Choose a server, new or already in use</li>
                        <li>Finish in the Drupal installer</li>
                    </ol>
                    <a href="{{ route('marketing.drupal-cms') }}"
                        class="mt-3 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">Starting with Drupal CMS</a>
                </div>
                <div class="py-6">
                    <h2 class="text-base font-semibold">Move an existing site</h2>
                    <ol class="mt-3 list-decimal space-y-1 pl-5 text-sm text-fg-muted">
                        <li>Import the repository from GitHub</li>
                        <li>Send the database and files with DDEV</li>
                        <li>Check it at a temporary address</li>
                        <li>Point your domain at it</li>
                    </ol>
                    <a href="{{ route('migrate') }}"
                        class="mt-3 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">Migration guide</a>
                </div>
            </div>
        </div>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="features" title="What Lifna does for every site">
        <x-marketing.features :items="$features" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="hosting" title="Where your sites run" alt
        intro="Two ways work today. The others are labelled with how far they have got.">
        <x-marketing.table :cols="['Option', 'What it means', 'Status']" :rows="$running" />
        <x-marketing.prose :paragraphs="[]" :link="['Compare Hetzner and DigitalOcean', route('marketing.providers')]" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="cost" title="A cost you can work out">
        <x-marketing.prose :paragraphs="[
            'You pay for the server, and a Lifna subscription based on how many production sites you run. There is no charge per visit, and adding a second site doesn’t mean paying for a second server.',
        ]" :link="['How the plans work', route('pricing')]" />
    </x-marketing.section>

    <x-marketing.section :n="4" id="servers" title="What you can do with your servers" alt
        intro="Start with one server and add more when you need them. These all work today.">
        <x-marketing.table :cols="['What you can do', 'How it works', 'Status']" :rows="$servers" />
        <x-marketing.prose :paragraphs="[
            'Some things you can’t do yet: keep a site’s staging on a different server from its production, move a site to another of your servers yourself, or spread one site over several servers.',
        ]" :link="['See what’s planned', '#roadmap']" />
    </x-marketing.section>

    <x-marketing.section :n="5" id="roadmap" title="Coming next"
        intro="None of these work yet. They are what we plan to build for servers and performance.">
        <x-marketing.features :items="$roadmap" :columns="4" />
    </x-marketing.section>

    <section class="border-t border-line bg-surface">
        <div class="mx-auto grid max-w-6xl gap-12 px-6 py-16 md:grid-cols-2">
            <div id="agencies">
                <h2 class="text-2xl font-semibold tracking-tight">For agencies</h2>
                <p class="mt-3 max-w-md text-[15px] leading-relaxed text-fg-muted">Keep every client’s site in one workspace. Share a server between small
                    clients, give large ones their
                    own, and choose who can deploy.</p>
                <a href="{{ route('marketing.agencies') }}"
                    class="mt-3 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">Lifna for agencies</a>
            </div>
            <div>
                <h2 class="text-2xl font-semibold tracking-tight">Yours to take away</h2>
                <p class="mt-3 max-w-md text-[15px] leading-relaxed text-fg-muted">Your code stays in your repository, and you can export the database and files
                    at any time. The agent on
                    your server is open source.</p>
                <a href="{{ route('marketing.self-hosted') }}"
                    class="mt-3 inline-block text-sm underline decoration-line-strong underline-offset-4 hover:decoration-fg">What you can host yourself</a>
            </div>
        </div>
    </section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
