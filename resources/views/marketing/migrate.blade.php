@php
    $offer = app(\App\Services\MarketingOffer::class);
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
                    "\$ ddev push lifna\nUploading db: 100%\nBacking up main first...\nChecking and importing the upload...\nData imported from DDEV.\nUploading files: 100%\nData imported from DDEV.",
            ],
            [
                'tab' => 'Check it at a temporary address',
                'badge' => 'Ready to check',
                'tone' => 'ok',
                'lead' => 'The site runs at a lifna.site address with your code, data and settings.',
                'rows' => [['ok', 'Develop', 'develop.acme-website.lifna.site', 'Live'], ['ok', 'Health', 'HTTP 200 · Drupal bootstrapped', 'OK']],
            ],
            [
                'tab' => 'Go live when ready',
                'badge' => 'Waiting for you',
                'tone' => 'waiting',
                'lead' => 'Add and verify your domain, then deploy. Production waits for a person, with a backup first.',
                'rows' => [
                    ['ok', 'Domain', 'www.acme.example · verified', 'Ready'],
                    ['ok', 'Backup', 'taken before deploy', 'Done'],
                    ['waiting', 'Production', 'main · a41c9e2', 'Waiting'],
                ],
            ],
        ],
    ];

    $before = [
        ['cells' => ['Composer', 'composer install works from the repository root']],
        ['cells' => ['PHP', "The site runs on PHP {$phpVersions}"]],
        ['cells' => ['Drupal version', 'It still receives security updates. If not, plan the upgrade alongside the move']],
        ['cells' => ['Configuration', 'Drupal configuration is committed if deploys import it']],
        ['cells' => ['Git', 'Uploaded files, database dumps and caches stay out of the repository']],
        ['cells' => ['Settings', 'Environment variables are listed, ready to add before the first deploy']],
    ];

    $cutover = [
        ['title' => 'The day before', 'text' => 'Lower the time-to-live on the DNS records you will change, so visitors pick up the new address sooner.'],
        [
            'title' => 'Freeze the content',
            'text' => 'Ask editors to stop, and switch off forms or orders if you can. Anything saved on the old site after your final copy stays there.',
        ],
        ['title' => 'Copy once more', 'text' => 'Run ddev push lifna again with a fresh database and files, then check the pages that matter.'],
        ['title' => 'Change DNS', 'text' => 'Point the domain at the address Lifna shows you. The certificate is issued once the record is visible.'],
        ['title' => 'Watch, then clean up', 'text' => 'Check errors, forms, email and scheduled jobs. Keep the old host for a few days before you cancel it.'],
    ];

    $faq = [
        [
            'Will my site go down while I move it?',
            'Your current host keeps serving visitors until you change DNS. Plan a short content freeze for the final copy, so nothing saved in between is lost.',
        ],
        [
            'Which Drupal versions can move?',
            "Composer-based Drupal sites, including Drupal CMS and Commerce Kickstart, that run on PHP {$phpVersions}. Drupal 10 stopped receiving security updates in December 2026, so plan the upgrade as part of the move.",
        ],
        [
            'What about Drupal 7?',
            'Lifna can’t host it as it is. Drupal 7 has to be rebuilt or migrated to a current version first, which is a separate project from moving host.',
        ],
        ['Do I need DDEV?', 'Yes, for now. The Lifna DDEV add-on sends the database and files with ddev push lifna. Uploading them in the browser is planned.'],
        ['Does my code have to be on GitHub?', 'Yes. GitHub is the only Git host Lifna connects to today.'],
    ];
@endphp
<x-marketing.page current="migrate" crumb="Drupal migration" title="Drupal Migration: Move Your Site to a New Server | Lifna Cloud"
    description="Move an existing Drupal site to Lifna: what to check first, the four steps, and a cut-over plan that keeps your old host serving until the DNS changes."
    :schema="[
        '@type' => 'HowTo',
        'name' => 'Move a Drupal site to Lifna Cloud',
        'step' => array_map(fn($s) => ['@type' => 'HowToStep', 'name' => $s['tab'], 'text' => $s['lead']], $migrate['steps']),
    ]">
    <x-marketing.hero eyebrow="Drupal migration" title="Move your Drupal site in four steps."
        lead="Bring the repository, the database and the files. Check everything at a temporary address while your current host carries on, then move the domain when you are ready.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Start the move</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('docs.setting-up-a-site')">Read the guide</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
        <div class="mt-12">
            <x-marketing.walkthrough :w="$migrate" />
        </div>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="before" title="Before you start"
        intro="Most moves that go wrong were going to go wrong here. Check these on the current site first.">
        <x-marketing.table :cols="['Check', 'What to confirm']" :rows="$before" />
        <x-marketing.cost-link />
    </x-marketing.section>

    <x-marketing.section :n="2" id="cut-over" title="A calm cut-over" alt intro="The four steps get a copy running. These get your visitors to it.">
        <x-marketing.features :items="$cutover" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="status" title="What you can use to move">
        <x-marketing.features :items="[
            [
                'logos' => ['github'],
                'title' => 'Import from GitHub',
                'text' => 'Lifna clones the repository and runs composer install.',
                'status' => 'available',
            ],
            ['title' => 'Data from DDEV', 'text' => 'One command sends the database and public files.', 'status' => 'available'],
            ['title' => 'Upload in the browser', 'text' => 'For teams that don’t use DDEV.', 'status' => $offer->status('browser_import')],
            [
                'title' => 'GitLab and Bitbucket',
                'text' => 'Import from other Git hosts.',
                'status' => $offer->status('other_git_hosts'),
            ],
        ]" />
        <x-marketing.prose class="mt-8" :paragraphs="['Moving several client sites? Decide the order first, and start with a small one.']" :link="['Moving an agency’s portfolio', route('marketing.agencies') . '#moving']" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
