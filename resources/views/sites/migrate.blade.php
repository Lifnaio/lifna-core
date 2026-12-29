@php
    $steps = [
        [
            'title' => 'Create the site from your repository',
            'body' =>
                'Choose the GitHub repository that holds your Drupal site, the server it should run on, and the PHP version it needs. Lifna builds it and deploys again whenever you push.',
            'action' => ['Connect a repository', route('sites.create', ['starter' => 'github'])],
        ],
        [
            'title' => 'Bring your database and files',
            'body' =>
                'You send them from your own computer with DDEV. On the new site, open Import and export, then Add a database and files. It has every command, the access token and the one-hour permission to write to Production.',
        ],
        [
            'title' => 'Check it on its Lifna address',
            'body' =>
                'Every site gets a Lifna address as soon as it is created. Look the site over there for as long as you need. Your domain is untouched, so your visitors still see the old site.',
        ],
        [
            'title' => 'Connect your domain when you are ready',
            'body' => 'Add your domain on the site’s Domains page and point its DNS record at Lifna. Visitors move across only when you change that record.',
        ],
    ];
@endphp
<x-app-layout title="Migrate a site">
    <x-lifna::page-header title="Migrate a site"
        subtitle="Bring an existing Drupal site to a server of yours. Your live site keeps running until you choose to switch." :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'Migrate a site']]" />

    <div class="max-w-3xl space-y-6">
        @if ($moving->isNotEmpty())
            <section aria-labelledby="moving-h" data-sites-moving>
                <h2 id="moving-h" class="mb-3 text-sm font-semibold text-fg">Sites you are moving</h2>
                <ul class="divide-y divide-line rounded-card border border-line bg-surface">
                    @foreach ($moving as $site)
                        @php
                            $progress = $migration->steps($site);
                            $next = $progress[$migration->position($progress)] ?? null;
                            $continue =
                                ($next['key'] ?? null) === 'data'
                                    ? route('exports.create', [$site->slug, 'tab' => 'import', 'env' => $site->productionEnvironment?->slug])
                                    : route('sites.show', $site->slug);
                        @endphp
                        <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                            <div class="min-w-0">
                                <a href="{{ route('sites.show', $site->slug) }}"
                                    class="font-medium text-fg hover:underline hover:underline-offset-4">{{ $site->name }}</a>
                                @if ($next)
                                    <p class="mt-0.5 text-sm text-fg-muted">Next: {{ lcfirst($next['title']) }}. {{ $next['detail'] }}</p>
                                @endif
                            </div>
                            <x-lifna::button size="sm" variant="secondary" :href="$continue"
                                aria-label="Continue moving {{ $site->name }}">Continue</x-lifna::button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section aria-labelledby="before-h">
            <h2 id="before-h" class="text-sm font-semibold text-fg">Before you start, you need</h2>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-fg-muted">
                <li>Your Drupal site’s code in a GitHub repository.</li>
                <li>A server in Lifna. <x-lifna::link :href="route('servers.index')">See your servers</x-lifna::link></li>
                <li>DDEV on your computer, to send the database and files.</li>
            </ul>
        </section>

        <ol class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface" data-migration-steps>
            @foreach ($steps as $step)
                <li id="migration-step-{{ $loop->iteration }}" class="flex scroll-mt-6 gap-4 p-4 sm:p-5" data-migration-step>
                    <span aria-hidden="true"
                        class="flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border border-line-strong text-xs font-semibold text-fg">{{ $loop->iteration }}</span>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-sm font-semibold text-fg"><span class="sr-only">Step {{ $loop->iteration }}: </span>{{ $step['title'] }}</h2>
                        <p class="mt-1 text-sm text-fg-muted">{{ $step['body'] }}</p>
                        @isset($step['code'])
                            <div class="mt-3">
                                <x-lifna::code-block language="shell">{{ $step['code'] }}</x-lifna::code-block>
                            </div>
                        @endisset
                        @isset($step['action'])
                            <x-lifna::button size="sm" class="mt-3" :href="$step['action'][1]"><x-lifna::brand-logo brand="github" size="sm" :mono="true"
                                    class="-ml-0.5" />{{ $step['action'][0] }}</x-lifna::button>
                        @endisset
                    </div>
                </li>
            @endforeach
        </ol>

        <p class="text-sm text-fg-muted">Lifna never changes your current site or its hosting. <x-lifna::link :href="route('docs.setting-up-a-site')">Read the setup
                guide</x-lifna::link></p>
    </div>
</x-app-layout>
