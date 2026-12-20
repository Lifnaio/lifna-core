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
                'This step is done from your own computer with DDEV. On the new site, open Export and prepare a Local dev kit, then run this command in your project to send your database and files to Lifna.',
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
<x-app-layout title="Move a site to Lifna">
    <x-page-header title="Move a site to Lifna" subtitle="Five steps, at your own pace. Your current site keeps running throughout." icon="lucide:arrow-right-left"
        :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'Move a site']]">
        <x-slot:actions>
            <x-button icon="lucide:github" :href="route('sites.create', ['starter' => 'github'])">Connect a repository</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-alert tone="info" title="Before you start" class="mb-5">You need a Drupal site kept in a GitHub repository, and DDEV on your computer to
        send the database and files. Lifna never changes your current site or its hosting.</x-alert>

    <x-card padding="p-0" data-migration-steps>
        <ol role="list" class="divide-y divide-line">
            @foreach ($steps as $step)
                <li class="flex gap-4 p-5" data-migration-step>
                    <span aria-hidden="true"
                        class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full border border-line bg-surface text-xs font-semibold text-fg">{{ $loop->iteration }}</span>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-sm font-semibold text-fg"><span class="sr-only">Step {{ $loop->iteration }}: </span>{{ $step['title'] }}</h2>
                        <p class="mt-1 text-sm text-fg-muted">{{ $step['body'] }}</p>
                        @isset($step['code'])
                            <pre class="mt-3 overflow-x-auto rounded-control border border-line bg-subtle px-3 py-2 font-mono text-xs text-fg" tabindex="0" role="region"
                                aria-label="Command"><code>{{ $step['code'] }}</code></pre>
                        @endisset
                        @isset($step['action'])
                            <x-button variant="secondary" size="sm" class="mt-3" :href="$step['action'][1]">{{ $step['action'][0] }}</x-button>
                        @endisset
                    </div>
                </li>
            @endforeach
        </ol>
    </x-card>
</x-app-layout>
