@php
    // "now" steps work today. "later" steps are planned and do nothing yet, so they are shown without an action.
    $steps = [
        [
            'state' => 'now',
            'title' => 'Connect your repository',
            'body' => 'Choose the GitHub repository that holds your Drupal site. Lifna creates the site from it and deploys when you push.',
            'action' => ['Connect a repository', route('sites.create', ['starter' => 'github'])],
        ],
        [
            'state' => 'later',
            'title' => 'Detect what the site needs',
            'body' =>
                'Lifna will read the repository and set the PHP version, services and build steps for you. For now you choose these when you create the site.',
        ],
        [
            'state' => 'now',
            'title' => 'Bring your database and files',
            'body' =>
                'Done from your own computer with DDEV. On the new site, open Export, prepare a Local dev kit, then run the command below to send your database and files to Lifna.',
            'code' => 'ddev push lifna',
        ],
        [
            'state' => 'later',
            'title' => 'Import in the browser',
            'body' => 'Uploading a database and files here, without a terminal, is planned.',
        ],
        [
            'state' => 'now',
            'title' => 'Choose where it runs',
            'body' => 'Pick shared hosting or a server of your own when you create the site. Ask Lifna if you need to move it later.',
        ],
        [
            'state' => 'later',
            'title' => 'A hosting recommendation',
            'body' => 'Lifna will suggest shared or dedicated hosting from the size and traffic of your site.',
        ],
        [
            'state' => 'now',
            'title' => 'Check it on a temporary Lifna address',
            'body' => 'Every site gets a Lifna address as soon as it is created, so you can look it over before any visitor sees it.',
        ],
        [
            'state' => 'later',
            'title' => 'Automatic checks before you switch',
            'body' => 'Lifna will compare the new site with the old one and show what improved before you move traffic.',
        ],
        [
            'state' => 'now',
            'title' => 'Connect your domain when you are ready',
            'body' => 'Add your domain on the site\'s Domains page and point its DNS record at Lifna. Your old site keeps serving until you do.',
        ],
    ];
@endphp
<x-app-layout title="Move a site to Lifna">
    <x-page-header title="Move a site to Lifna" subtitle="What you can do today, and what is on the way." icon="lucide:arrow-right-left" :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => 'Move a site']]">
        <x-slot:actions>
            <x-button icon="lucide:github" :href="route('sites.create', ['starter' => 'github'])">Connect a repository</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-alert tone="info" title="Drupal sites on GitHub" class="mb-5">Lifna can move Drupal sites kept in a GitHub repository. Steps marked "Coming later"
        are planned and are not available yet.</x-alert>

    <x-card padding="p-0" data-migration-steps>
        <ol role="list" class="divide-y divide-line">
            @foreach ($steps as $step)
                <li class="flex gap-4 p-5 {{ $step['state'] === 'later' ? 'bg-subtle/60' : '' }}" data-migration-step="{{ $step['state'] }}">
                    <span aria-hidden="true"
                        class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full border text-xs font-semibold {{ $step['state'] === 'later' ? 'border-dashed border-line-control text-fg-muted' : 'border-line bg-surface text-fg' }}">{{ $loop->iteration }}</span>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <h2 class="text-sm font-semibold {{ $step['state'] === 'later' ? 'text-fg-muted' : 'text-fg' }}">{{ $step['title'] }}</h2>
                            @if ($step['state'] === 'later')
                                <x-badge icon="lucide:clock">Coming later</x-badge>
                            @else
                                <x-badge tone="success" icon="lucide:check">Available now</x-badge>
                            @endif
                        </div>
                        <p class="mt-1 text-sm text-fg-muted">{{ $step['body'] }}</p>
                        @isset($step['code'])
                            <pre class="mt-3 overflow-x-auto rounded-control border border-line bg-subtle px-3 py-2 font-mono text-xs text-fg"><code>{{ $step['code'] }}</code></pre>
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
