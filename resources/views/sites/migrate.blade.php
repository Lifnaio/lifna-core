@php
    $steps = [
        [
            'title' => 'Connect your repository',
            'body' => 'Choose the GitHub repository that holds your Drupal site. Lifna creates the site from it and deploys again whenever you push.',
            'action' => ['Connect a repository', route('sites.create', ['starter' => 'github'])],
        ],
        [
            'title' => 'Choose where it runs',
            'body' =>
                'On the same form, pick shared hosting or a server of your own, and the PHP version your site needs. Ask Lifna if you need to move it later.',
            'action' => ['Read the setup guide', route('docs.setting-up-a-site')],
        ],
        [
            'title' => 'Bring your database and files',
            'body' =>
                'This step is done from your own computer with DDEV. On the new site, open Export, then Work locally with DDEV. Allow uploads to production for an hour and create a DDEV access token that can push. Connect your project with the command it shows, then run this one to send your database and files. Lifna takes a backup first.',
            'code' => 'ddev push lifna',
        ],
        [
            'title' => 'Check it on its Lifna address',
            'body' =>
                'Every site gets a Lifna address as soon as it is created. Look the site over there for as long as you need. No visitor sees it and your domain is untouched.',
        ],
        [
            'title' => 'Connect your domain when you are ready',
            'body' => 'Add your domain on the site\'s Domains page and point its DNS record at Lifna. Visitors move across only when you change that record.',
        ],
    ];
@endphp
<x-app-layout title="Migrate a site">
    <x-lifna::page-header title="Migrate a site"
        subtitle="Bring an existing Drupal site to Lifna on its own Lifna address. Your live site keeps running until you choose to switch." :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'Migrate a site']]" />

    <div class="grid gap-6 lg:grid-cols-[14rem_minmax(0,1fr)] lg:gap-10">
        <nav aria-label="Migration steps">
            <ol class="space-y-1">
                @foreach ($steps as $step)
                    <li>
                        <a href="#migration-step-{{ $loop->iteration }}"
                            class="flex items-center gap-3 rounded-control px-2 py-1.5 text-fg-muted hover:bg-subtle hover:text-fg">
                            <span class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border border-line-strong text-2xs font-semibold"
                                aria-hidden="true">{{ $loop->iteration }}</span>
                            <span>{{ $step['title'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ol>
            <p class="mt-4 hidden border-t border-line pt-4 text-xs text-fg-muted lg:block">Lifna never changes your current site or its hosting. Visitors
                move only when you change your domain's DNS.</p>
        </nav>

        <div class="min-w-0 max-w-3xl space-y-6" data-migration-steps>
            <x-lifna::alert tone="info" title="Before you start">You need a Drupal site kept in a GitHub repository, and DDEV on your computer to send
                the database and files.</x-lifna::alert>
            @foreach ($steps as $step)
                <section id="migration-step-{{ $loop->iteration }}" class="scroll-mt-6" data-migration-step>
                    <x-lifna::card :level="2">
                        <div class="flex gap-4">
                            <span aria-hidden="true"
                                class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-fg text-xs font-semibold text-fg-inverse">{{ $loop->iteration }}</span>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-sm font-semibold text-fg"><span class="sr-only">Step {{ $loop->iteration }}: </span>{{ $step['title'] }}</h2>
                                <p class="mt-1 text-sm text-fg-muted">{{ $step['body'] }}</p>
                                @isset($step['code'])
                                    <div class="mt-3">
                                        <x-lifna::code-block language="shell">{{ $step['code'] }}</x-lifna::code-block>
                                    </div>
                                @endisset
                                @isset($step['action'])
                                    <x-lifna::button variant="secondary" size="sm" class="mt-3" :href="$step['action'][1]">{{ $step['action'][0] }}</x-lifna::button>
                                @endisset
                            </div>
                        </div>
                    </x-lifna::card>
                </section>
            @endforeach

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-5">
                <x-lifna::button variant="ghost" icon="lucide:arrow-left" :href="route('sites.index')">Back</x-lifna::button>
                <x-lifna::button :href="route('sites.create', ['starter' => 'github'])"><x-lifna::brand-logo brand="github" size="sm" :mono="true" class="-ml-0.5" />Connect a
                    repository</x-lifna::button>
            </div>
        </div>
    </div>
</x-app-layout>
