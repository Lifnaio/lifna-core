@php
    $offer = app(\App\Services\MarketingOffer::class);
    $previewEnvs = config('lifna.max_preview_environments');

    $steps = [
        ['Work locally', 'Build the change with DDEV. Fetch a copy of the site first if you need real content.', 'ddev pull lifna'],
        ['Push a branch', 'Push to GitHub as you normally would.', 'git push origin feature/new-header'],
        ['Create the preview', 'Choose the branch in Lifna. It builds a separate Drupal site with its own address, database and files.', null],
        ['Share the link', 'If the branch has an open pull request, Lifna adds the preview’s link to it.', null],
        ['Keep pushing', 'Each push to the branch deploys to the preview.', null],
        ['Merge', 'The preview is removed when the pull request merges. Production waits for you to deploy.', null],
    ];

    $scrubbed = [
        ['cells' => ['User email addresses', 'Replaced with addresses that can’t receive mail']],
        ['cells' => ['Passwords and sessions', 'Cleared, so nobody can sign in with a production password']],
        ['cells' => ['Webform and contact submissions', 'Deleted']],
        ['cells' => ['Drupal’s log', 'Emptied']],
        ['cells' => ['Names, comments, orders and custom fields', 'Not changed. Decide whether reviewers may see them']],
    ];

    $which = [
        ['How long it lasts', 'As long as the site', 'As long as the branch'],
        ['What it is for', 'Checking several changes together before a release', 'Checking one change on its own'],
        ['Who looks at it', 'The team, and clients before a launch', 'The reviewer and whoever asked for the change'],
        ['Watch out for', 'Unfinished work from different people mixing', 'Leaving old ones running'],
    ];

    $faq = [
        [
            'Are previews created for every pull request?',
            'Not today. You choose the branches worth previewing. That keeps your server’s memory for the changes someone will look at.',
        ],
        ['How many can a site have?', "Up to {$previewEnvs} test and preview environments at once."],
        [
            'Do previews use production’s environment variables?',
            'At the moment a preview inherits variables from the environment it was made from, and you can override any of them. Use test keys for payments and email. Keeping production secrets out of previews by default is in development.',
        ],
        [
            'Can search engines find a preview?',
            'You can hide an environment from search engines or limit it to certain IP addresses. Check that setting before you share a link widely.',
        ],
        [
            'What about configuration changes?',
            'Commit your exported configuration. Lifna imports it when it deploys, so the preview tests the import as well as the code.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.previews" crumb="Drupal preview environments" checked="2026-12-21"
    title="Drupal Preview Environments for Any Branch | Lifna Cloud"
    description="Give a Git branch its own working Drupal site, with a copy of production’s content and personal data scrubbed. How to use previews with DDEV and GitHub.">
    <x-marketing.hero eyebrow="Drupal preview environments" title="See the change working before you merge it."
        lead="A code review tells you what changed. A preview shows whether the menu still opens, the view still loads and the editor can find the new field. Give a branch its own copy of the site and look.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('docs.setting-up-a-site') . '#use-preview-environments'">Read the docs</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="workflow" title="From DDEV to production">
        <ol class="mt-8 border-b border-line">
            @foreach ($steps as [$title, $text, $code])
                <li class="grid grid-cols-[2.5rem_minmax(0,1fr)] gap-x-4 border-t border-line py-5">
                    <span class="font-mono text-[13px] text-accent-fg" aria-hidden="true">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                    <div>
                        <h3 class="text-[15px] font-semibold">{{ $title }}</h3>
                        <p class="mt-1 max-w-2xl text-sm leading-relaxed text-fg-muted">{{ $text }}</p>
                        @if ($code)
                            <pre class="mt-3 overflow-x-auto rounded-control bg-[#17171c] p-3 font-mono text-xs text-[#e4e4e8]" tabindex="0">{{ $code }}</pre>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </x-marketing.section>

    <x-marketing.section :n="2" id="data" title="What happens to personal data" alt
        intro="When Lifna copies production into another environment, it runs these rules on the copy. They cover Drupal’s usual places, not everything your site might store.">
        <x-marketing.table :cols="['Data', 'In the copy']" :rows="$scrubbed" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="test-or-preview" title="A test environment or a preview?">
        <x-marketing.compare-table :cols="['', 'Test environment', 'Preview']" :rows="$which" />
    </x-marketing.section>

    <x-marketing.section :n="4" id="status" title="What is ready" alt>
        <x-marketing.features :items="[
            ['title' => 'Preview any branch', 'text' => 'With its own address, database, files and deploy history.', 'status' => 'available'],
            ['logos' => ['github'], 'title' => 'Link on the pull request', 'text' => 'Reviewers can open the preview from GitHub.', 'status' => 'available'],
            ['title' => 'Production waits for you', 'text' => 'Production deploys are manual unless you change that.', 'status' => 'available'],
            [
                'title' => 'Production secrets kept out',
                'text' => 'Previews start without production’s own variables unless you share them.',
                'status' => $offer->status('previews_without_production_secrets'),
            ],
            [
                'logos' => ['gitlab', 'bitbucket'],
                'title' => 'GitLab and Bitbucket',
                'text' => 'Today, sites connect to GitHub.',
                'status' => $offer->status('other_git_hosts'),
            ],
        ]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
