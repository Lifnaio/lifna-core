<!DOCTYPE html>
<html lang="en" class="scroll-smooth">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lifna Cloud — Simple Drupal hosting that keeps itself up to date</title>
    <meta name="description"
        content="Lifna is managed Drupal hosting with production, test and preview environments, nightly security updates, verified backups, workers, error tracking and a CLI. EU-hosted and open source.">
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    @vite('resources/css/app.css')
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background: #F8FAFC;
        }
    </style>
    @guest
        <x-app-notifications />
    @endguest
</head>

@php
    $price = '£' . number_format(config('lifna.base_price_pence') / 100);
    $trialDays = config('lifna.free_trial_days');
    $visits = number_format(config('lifna.usage_limits.visits'));
    $storageGb = (int) round(config('lifna.storage.included_mb') / 1024);
    $previewEnvs = config('lifna.max_preview_environments');
    $phpVersions = implode(', ', config('lifna.supported_php_versions'));

    $tour = [
        [
            'id' => 'environments',
            'eyebrow' => 'Environments',
            'title' => 'Production, test and a preview for every branch.',
            'copy' =>
                'Every site starts with a live environment and a test one. Add previews for feature branches and they branch from their parent, with the same code, database and settings, so you can check a change before it goes anywhere near production.',
            'points' => [
                'Push to deploy from GitHub',
                "Up to {$previewEnvs} preview environments per site",
                'Clone the live database and files into any test environment',
            ],
            'image' => 'site-overview',
            'alt' => 'A site in Lifna with its production, develop and preview environments',
        ],
        [
            'id' => 'deploys',
            'eyebrow' => 'Deploys',
            'title' => 'Deploys you can approve, not just hope for.',
            'copy' =>
                'Production deploys wait for a person by default. Lifna takes a backup first, runs your build and deploy commands, and shows each step as it happens. If the build fails, the site keeps running the code that worked.',
            'points' => [
                'Manual or automatic deploys per environment',
                'Your own Composer, npm and Drush commands',
                'Health checks, Drupal logs and a browser shell',
            ],
            'image' => 'environment',
            'alt' => 'A production environment in Lifna with deploy controls and environment health',
        ],
        [
            'id' => 'workers',
            'eyebrow' => 'Workers and scheduled jobs',
            'title' => 'Queues and cron without a server to babysit.',
            'copy' =>
                'Run Drupal queue workers and long-running processes next to your site, and schedule commands like cron or a nightly import. Lifna restarts workers when they stop and after every deploy.',
            'points' => [
                'Queue workers with their own process count',
                'Cron schedules with the last run and its output',
                'Same code, database and variables as the site',
            ],
            'image' => 'workers',
            'alt' => 'Queue workers and scheduled jobs for an environment in Lifna',
        ],
        [
            'id' => 'errors',
            'eyebrow' => 'Error tracking',
            'title' => 'See PHP errors before your client does.',
            'copy' =>
                'Lifna catches unhandled errors on each environment and groups them by cause, with the stack trace, the request and the commit where each one first appeared. Resolve or ignore them as you work.',
            'points' => ['Grouped issues with occurrence counts', 'Stack traces with your code first', 'Built in, with nothing to install in Drupal'],
            'image' => 'error-tracking',
            'alt' => 'A list of grouped PHP errors for an environment in Lifna',
        ],
        [
            'id' => 'variables',
            'eyebrow' => 'Variables',
            'title' => 'Secrets stay out of your repository.',
            'copy' =>
                'Set API keys and settings once for the whole site, then override them per environment. Values are encrypted at rest and Drupal reads them with getenv(). Paste a whole .env file when you move a site in.',
            'points' => [
                'Site-wide values with per-environment overrides',
                'Encrypted at rest, revealed only on request',
                'Changes on production wait for the next deploy',
            ],
            'image' => 'variables',
            'alt' => 'Site-wide variables in Lifna with an explanation of inheritance',
        ],
        [
            'id' => 'backups',
            'eyebrow' => 'Backups',
            'title' => 'Daily backups that are checked, not assumed.',
            'copy' =>
                'Lifna backs up the database and files every night and before every deploy, copies them off the server and verifies them. Download a backup or restore it in a couple of clicks.',
            'points' => ['Nightly and pre-deploy backups', 'Stored off-site in EU object storage', 'One-click restore and download'],
            'image' => 'backups',
            'alt' => 'A list of verified backups with restore buttons in Lifna',
        ],
    ];

    $more = [
        [
            'lucide:shield-check',
            'Nightly security updates',
            'Lifna checks Composer security advisories every night, prepares the update on its own environment, runs your checks and asks you to approve it.',
        ],
        [
            'lucide:sparkles',
            'Drupal CMS, Commerce or core',
            'Start from Drupal CMS, Commerce Kickstart or bare Drupal core, or connect a repository you already have.',
        ],
        ['lucide:code', "PHP {$phpVersions}", 'Pick the PHP version per environment and try an upgrade on a test environment before production.'],
        ['lucide:zap', 'Redis, Meilisearch and CDN', 'Turn on Redis caching and Meilisearch search per site, and put a CDN in front with one click.'],
        ['lucide:mail', 'Email that arrives', 'Send Drupal mail through the Lifna relay on your own domain, or bring your own SMTP server.'],
        ['lucide:globe', 'Domains and HTTPS', 'Add your domains, verify DNS and get certificates issued and renewed for you.'],
        ['lucide:users', 'Teams and roles', 'Share sites with a team, invite people by email and choose who can deploy.'],
        ['lucide:download', 'No lock-in', 'Export the code, database and files of any site whenever you like. It is plain Drupal.'],
        ['lucide:map-pin', 'EU-hosted, GDPR-aware', 'Sites and backups stay in the EU, with a DPA and a published list of subprocessors.'],
    ];
@endphp

<body class="text-slate-900 antialiased">

    <nav class="fixed inset-x-0 top-0 z-50 border-b border-slate-200 bg-white/90 backdrop-blur-xl">
        <div class="mx-auto flex h-16 max-w-7xl items-center justify-between px-5 sm:px-6 lg:px-8">
            <a href="{{ route('welcome') }}" class="flex items-center gap-2">
                <x-application-logo markClass="w-9 h-9 rounded-lg" textClass="text-lg font-semibold tracking-tight text-slate-900" />
            </a>
            <div class="hidden items-center gap-7 text-sm font-medium text-slate-600 md:flex">
                <a href="#features" class="hover:text-slate-950">Features</a>
                <a href="#developers" class="hover:text-slate-950">Developers</a>
                <a href="#pricing" class="hover:text-slate-950">Pricing</a>
                <a href="#agency" class="hover:text-slate-950">Agencies</a>
                <a href="{{ route('docs.index') }}" class="hover:text-slate-950">Docs</a>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('login') }}" class="px-3 py-2 text-sm font-semibold text-slate-700 hover:text-slate-950">Sign in</a>
                <a href="{{ route('register') }}"
                    class="rounded-lg bg-purple-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-purple-800">Create an account</a>
            </div>
        </div>
    </nav>

    <main>
        <section
            class="relative overflow-hidden border-b border-slate-200 bg-gradient-to-b from-purple-50 via-slate-50 to-white px-5 pt-32 text-slate-950 sm:px-6 lg:px-8">
            <div class="absolute inset-x-0 top-0 h-[36rem] bg-[radial-gradient(circle_at_50%_0%,rgba(167,139,250,0.25),transparent_60%)]"></div>
            <div class="relative mx-auto max-w-5xl text-center">
                <div class="mb-6 inline-flex items-center gap-2 rounded-full bg-purple-100 px-3 py-1 text-xs font-medium text-purple-800">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
                    Early access for Drupal teams and agencies
                </div>
                <h1 class="text-5xl font-bold leading-[1.05] tracking-tight sm:text-6xl lg:text-7xl">
                    Simple Drupal hosting that <span class="text-purple-700">keeps itself up to date.</span>
                </h1>
                <p class="mx-auto mt-6 max-w-2xl text-lg leading-8 text-slate-600">
                    Production, test and preview environments, nightly security updates, verified backups, workers and error tracking.
                    Everything a Drupal site needs to stay healthy, without a server to look after.
                </p>
                <div class="mt-9 flex flex-col justify-center gap-3 sm:flex-row">
                    <a href="{{ route('register') }}"
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-purple-700 px-6 py-3.5 text-base font-semibold text-white shadow-sm hover:bg-purple-800">
                        Create an account
                        <iconify-icon icon="lucide:arrow-right"></iconify-icon>
                    </a>
                    <a href="#features"
                        class="inline-flex items-center justify-center rounded-lg border border-slate-200 bg-white px-6 py-3.5 text-base font-semibold text-slate-900 shadow-sm hover:bg-slate-50">
                        See it in action
                    </a>
                </div>
                <p class="mt-6 text-sm text-slate-500">{{ $trialDays }}-day free trial on every site. Open source, EU-hosted.</p>
            </div>

            <div class="relative mx-auto mt-16 max-w-6xl">
                <div class="rounded-t-[1.75rem] border border-b-0 border-slate-200 bg-white p-2 pb-0 shadow-2xl shadow-purple-200/60 sm:p-3 sm:pb-0">
                    <div class="flex items-center gap-1.5 px-3 pb-2.5 pt-1">
                        <span class="h-2.5 w-2.5 rounded-full bg-slate-200"></span>
                        <span class="h-2.5 w-2.5 rounded-full bg-slate-200"></span>
                        <span class="h-2.5 w-2.5 rounded-full bg-slate-200"></span>
                    </div>
                    <img src="{{ asset('images/marketing/dashboard.webp') }}" width="2560" height="1600"
                        alt="The Lifna dashboard showing four Drupal sites, failed deploys, security updates and open tickets"
                        class="block w-full rounded-t-2xl">
                </div>
            </div>
        </section>

        <section id="features" class="scroll-mt-16 bg-slate-50 px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-7xl">
                <div class="mx-auto mb-20 max-w-2xl text-center">
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">Features</p>
                    <h2 class="mt-3 text-4xl font-bold tracking-tight text-slate-950">Built for Drupal sites that need to stay alive.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-600">These are real screens from Lifna, not mockups.</p>
                </div>

                <div class="space-y-24 lg:space-y-32">
                    @foreach ($tour as $index => $item)
                        <div id="{{ $item['id'] }}"
                            class="scroll-mt-24 grid items-center gap-10 lg:gap-16 {{ $index % 2 ? 'lg:grid-cols-[1.2fr_0.8fr]' : 'lg:grid-cols-[0.8fr_1.2fr]' }}">
                            <div class="{{ $index % 2 ? 'lg:order-2' : '' }}">
                                <p class="text-sm font-bold uppercase tracking-wider text-purple-700">{{ $item['eyebrow'] }}</p>
                                <h3 class="mt-3 text-3xl font-bold tracking-tight text-slate-950">{{ $item['title'] }}</h3>
                                <p class="mt-4 text-base leading-7 text-slate-600">{{ $item['copy'] }}</p>
                                <ul class="mt-6 space-y-3 text-sm text-slate-700">
                                    @foreach ($item['points'] as $point)
                                        <li class="flex gap-2">
                                            <iconify-icon icon="lucide:check" class="mt-0.5 shrink-0 text-emerald-600"></iconify-icon>
                                            <span>{{ $point }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                            <div class="{{ $index % 2 ? 'lg:order-1' : '' }}">
                                <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white p-1.5 shadow-xl shadow-slate-300/50">
                                    <img src="{{ asset('images/marketing/' . $item['image'] . '.webp') }}" width="2560" height="1600"
                                        alt="{{ $item['alt'] }}" loading="lazy" class="block w-full rounded-xl">
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section id="more" class="bg-white px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-7xl">
                <div class="mb-12 max-w-2xl">
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">And the rest</p>
                    <h2 class="mt-3 text-4xl font-bold tracking-tight text-slate-950">The jobs nobody wants, already done.</h2>
                </div>
                <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                    @foreach ($more as [$icon, $title, $copy])
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-6">
                            <div class="mb-4 flex h-11 w-11 items-center justify-center rounded-2xl bg-purple-100 text-purple-700">
                                <iconify-icon icon="{{ $icon }}" class="text-xl"></iconify-icon>
                            </div>
                            <h3 class="text-lg font-bold text-slate-950">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section id="developers" class="scroll-mt-16 border-y border-slate-200 bg-slate-50 px-5 py-24 text-slate-950 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-7xl items-center gap-12 lg:grid-cols-2">
                <div>
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">For developers</p>
                    <h2 class="mt-3 text-4xl font-bold tracking-tight">Work from your terminal, your DDEV project or your AI assistant.</h2>
                    <div class="mt-8 space-y-6">
                        @foreach ([['lucide:terminal', 'Lifna CLI', 'Open a shell, run Drush and pull the database or files from any environment. There is no SSH key to manage: you sign in once in the browser.'], ['lucide:container', 'DDEV add-on', 'ddev pull lifna brings a copy of the site into your local DDEV project, and ddev push lifna sends it back to a test environment.'], ['lucide:bot', 'MCP server', 'Connect Claude or another AI assistant to your account. It can check sites, read logs and deploys, and asks you to confirm anything that touches production.'], ['lucide:github', 'GitHub built in', 'Install the Lifna GitHub App on a repository and every push deploys to the matching environment.']] as [$icon, $title, $copy])
                            <div class="flex gap-4">
                                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-purple-100 text-purple-700">
                                    <iconify-icon icon="{{ $icon }}" class="text-lg"></iconify-icon>
                                </div>
                                <div>
                                    <h3 class="font-bold">{{ $title }}</h3>
                                    <p class="mt-1 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="overflow-hidden rounded-2xl border border-slate-800 bg-slate-950 shadow-xl shadow-slate-300/50">
                    <div class="flex items-center gap-1.5 border-b border-white/10 px-4 py-3">
                        <span class="h-2.5 w-2.5 rounded-full bg-white/20"></span>
                        <span class="h-2.5 w-2.5 rounded-full bg-white/20"></span>
                        <span class="h-2.5 w-2.5 rounded-full bg-white/20"></span>
                    </div>
                    <pre class="overflow-x-auto p-5 font-mono text-sm leading-7 text-slate-300"><span class="text-slate-500"># Install once</span>
<span class="text-purple-300">$</span> brew install lifnaio/tap/lifna
<span class="text-purple-300">$</span> lifna login

<span class="text-slate-500"># Work with any environment</span>
<span class="text-purple-300">$</span> lifna shell my-site.develop
<span class="text-purple-300">$</span> lifna drush my-site.main cr
<span class="text-purple-300">$</span> lifna db pull my-site.main

<span class="text-slate-500"># Or from a DDEV project</span>
<span class="text-purple-300">$</span> ddev pull lifna</pre>
                </div>
            </div>
        </section>

        <section id="servers" class="bg-white px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-6xl gap-6 md:grid-cols-2">
                <div class="rounded-2xl border border-slate-200 bg-slate-50 p-8">
                    <div class="mb-4 flex h-11 w-11 items-center justify-center rounded-2xl bg-purple-100 text-purple-700">
                        <iconify-icon icon="lucide:server" class="text-xl"></iconify-icon>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <h3 class="text-2xl font-bold tracking-tight text-slate-950">Your own servers</h3>
                        <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">Coming soon</span>
                    </div>
                    <p class="mt-3 text-sm leading-6 text-slate-600">Sites run on Lifna's shared servers today. Soon you can connect a server you pay for
                        directly, at Hetzner or any Ubuntu machine with Docker, and Lifna will run your sites on it with the same dashboard. The Pod agent
                        only dials out, and Lifna never gets a shell on your host.</p>
                </div>
                <div class="rounded-2xl border border-slate-200 bg-slate-50 p-8">
                    <div class="mb-4 flex h-11 w-11 items-center justify-center rounded-2xl bg-purple-100 text-purple-700">
                        <iconify-icon icon="lucide:git-fork" class="text-xl"></iconify-icon>
                    </div>
                    <h3 class="text-2xl font-bold tracking-tight text-slate-950">Open source</h3>
                    <p class="mt-3 text-sm leading-6 text-slate-600">The Lifna platform, its CLI, the DDEV add-on and the Pod agent are open source on GitHub.
                        Read how your sites are run, suggest a change, or host it yourself.</p>
                    <a href="https://github.com/lifnaio/lifna-core" rel="noopener"
                        class="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-purple-700 hover:text-purple-900">
                        <iconify-icon icon="lucide:github"></iconify-icon> lifnaio/lifna-core
                    </a>
                </div>
            </div>
        </section>

        <section id="roadmap" class="scroll-mt-16 border-t border-slate-200 bg-white px-5 pb-24 pt-20 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-6xl">
                <div class="mb-10 max-w-2xl">
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">Roadmap</p>
                    <h2 class="mt-3 text-4xl font-bold tracking-tight text-slate-950">Coming next for performance.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-600">Every site already gets response times, the slowest pages and PHP errors built in.
                        Next, bring the profiling tools your team already uses.</p>
                </div>
                <div class="grid gap-6 md:grid-cols-2">
                    @foreach ([['lucide:activity', 'New Relic', 'Connect your own New Relic account and the PHP agent turns on for every environment, with Drupal transaction traces, slow queries and hooks.'], ['lucide:flame', 'Blackfire', 'Profile a slow page from your browser or the Lifna CLI and see exactly which function, query or service call is costing the time.']] as [$icon, $title, $copy])
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-8">
                            <div class="mb-4 flex h-11 w-11 items-center justify-center rounded-2xl bg-purple-100 text-purple-700">
                                <iconify-icon icon="{{ $icon }}" class="text-xl"></iconify-icon>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <h3 class="text-2xl font-bold tracking-tight text-slate-950">{{ $title }}</h3>
                                <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800">On the roadmap</span>
                            </div>
                            <p class="mt-3 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section id="pricing" class="scroll-mt-16 bg-slate-50 px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-6xl items-center gap-8 lg:grid-cols-[0.85fr_1.15fr]">
                <div>
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">Pricing</p>
                    <h2 class="mt-3 text-4xl font-bold tracking-tight text-slate-950">One price per live site.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-600">Build for free, go live when you're ready, and only add more when a site
                        outgrows its allowance.</p>
                </div>
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="rounded-2xl border border-slate-200 bg-white p-7 shadow-sm">
                        <p class="text-sm font-bold text-slate-500">Free trial</p>
                        <p class="mt-3 text-4xl font-bold text-slate-950">Free</p>
                        <p class="mt-2 text-sm text-slate-600">{{ $trialDays }} days to build and test before going live.</p>
                        <ul class="mt-6 space-y-3 text-sm text-slate-700">
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Every feature on this page</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Lifna preview URLs</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> No card needed to start</li>
                        </ul>
                    </div>
                    <div class="rounded-2xl border-2 border-purple-700 bg-white p-7 shadow-xl shadow-purple-900/10">
                        <p class="text-sm font-bold text-purple-700">Live site</p>
                        <p class="mt-3 text-4xl font-bold text-slate-950">{{ $price }}<span class="text-lg font-semibold text-slate-500">/month</span>
                        </p>
                        <p class="mt-2 text-sm text-slate-600">Per live site, with {{ $visits }} visits/month included.</p>
                        <ul class="mt-6 space-y-3 text-sm text-slate-700">
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Custom domains and HTTPS</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Live and test environments</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Security updates and daily backups</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> {{ $storageGb }} GB storage, then add-on blocks
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>

        <section id="agency" class="scroll-mt-16 bg-white px-5 py-24 sm:px-6 lg:px-8">
            <div
                class="mx-auto grid max-w-6xl gap-8 rounded-2xl border border-purple-100 bg-gradient-to-br from-purple-50 to-white p-8 text-slate-950 shadow-sm lg:grid-cols-[0.9fr_1.1fr] lg:p-12">
                <div>
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">For agencies</p>
                    <h2 class="mt-3 text-4xl font-bold tracking-tight">Host client Drupal sites with less busywork.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-600">One place for every client site, a team that can share the work, and billing that
                        your clients can pay directly.</p>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach ([['Every client site in one place', 'See failed deploys and pending security updates across all of them.'], ['Teams and roles', 'Invite your developers and decide who can deploy to production.'], ['Add your markup', 'Set client-facing prices over the Lifna cost, and let clients pay directly.']] as [$title, $copy])
                        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                            <h3 class="font-bold">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section id="interest" class="bg-slate-50 px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-3xl rounded-2xl border border-slate-200 bg-white p-8 text-center shadow-sm shadow-slate-200/70">
                <x-logo class="justify-center" markClass="w-12 h-12 rounded-lg" textClass="text-2xl font-semibold text-slate-950" />
                <h2 class="mt-6 text-4xl font-bold tracking-tight text-slate-950">Start your first Drupal site today.</h2>
                <p class="mx-auto mt-4 max-w-xl text-base leading-7 text-slate-600">Sign up with GitHub or your email address. Every site gets a
                    {{ $trialDays }}-day free trial.
                    Running several client sites? Register interest and we'll help you move them over.</p>
                <div class="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
                    <a href="{{ route('register') }}"
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-purple-700 px-6 py-3.5 text-base font-semibold text-white shadow-sm hover:bg-purple-800">
                        Create an account
                        <iconify-icon icon="lucide:arrow-right"></iconify-icon>
                    </a>
                    <a href="{{ route('interest.create') }}"
                        class="inline-flex items-center justify-center rounded-lg border border-slate-200 bg-white px-6 py-3.5 text-base font-semibold text-slate-900 shadow-sm hover:bg-slate-50">
                        Register interest
                    </a>
                    <a href="{{ route('login') }}" class="px-4 py-3 text-sm font-semibold text-slate-600 hover:text-slate-950">Already have an account? Sign
                        in</a>
                </div>
            </div>
        </section>
    </main>

    <footer class="border-t border-slate-200 bg-white px-5 py-10 text-sm text-slate-500 sm:px-6 lg:px-8">
        <div class="mx-auto flex max-w-7xl flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <x-logo markClass="w-8 h-8 rounded-lg" textClass="font-semibold tracking-tight text-slate-900" />
                <span>Simple Drupal hosting.</span>
            </div>
            <div class="flex flex-wrap gap-5">
                <a href="{{ route('docs.index') }}" class="hover:text-slate-950">Docs</a>
                <a href="https://github.com/lifnaio" rel="noopener" class="hover:text-slate-950">GitHub</a>
                <a href="{{ route('privacy') }}" class="hover:text-slate-950">Privacy</a>
                <a href="{{ route('terms') }}" class="hover:text-slate-950">Terms</a>
                <a href="{{ route('dpa') }}" class="hover:text-slate-950">DPA</a>
                <a href="{{ route('cookies') }}" class="hover:text-slate-950">Cookies</a>
                <a href="{{ route('subprocessors') }}" class="hover:text-slate-950">Subprocessors</a>
            </div>
        </div>
    </footer>

</body>

</html>
