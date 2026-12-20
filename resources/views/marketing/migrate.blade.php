@php
    $price = '£' . number_format(config('lifna.base_price_pence') / 100);
    $trialDays = config('lifna.free_trial_days');
    $phpVersions = implode(', ', config('lifna.supported_php_versions'));

    $nav = [
        ['Migrate', route('migrate'), true],
        ['Features', route('welcome') . '#features', false],
        ['Security', 'https://lifna.io/security-updates/', false],
        ['Pricing', route('pricing'), false],
        ['Agencies', route('welcome') . '#agencies', false],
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
                'terminal' => "\$ ddev push lifna\nDatabase  acme.sql.gz    186 MB  done\nFiles     files.tar.gz   1.2 GB  done",
            ],
            [
                'tab' => 'Check on a preview',
                'badge' => 'Preview ready',
                'tone' => 'ok',
                'lead' => 'Try it on a test environment with the same code, data and settings.',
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
        ['cells' => ['Configuration', 'Drupal configuration is committed if deploys import it']],
        ['cells' => ['Git', 'Uploaded files, database dumps and caches stay out of the repository']],
        ['cells' => ['Settings', 'Environment variables are listed, ready to add before the first deploy']],
    ];

    $faq = [
        ['Do I need DDEV?', 'It is the quickest way to push the database and files: the Lifna DDEV add-on adds ddev push lifna and ddev pull lifna.'],
        ['Will my site go down while I move it?', 'No. Your current host keeps serving the site until you point your domain at Lifna.'],
        ['Which sites can move?', "Composer-based Drupal sites, including Drupal CMS and Commerce Kickstart, on PHP {$phpVersions}."],
        ['Can you move several client sites for us?', 'Agencies can register interest and we will help plan the move.'],
    ];
@endphp
<x-marketing.layout product="Cloud" title="Migrate a Drupal Site to Lifna Cloud in Four Steps"
    description="Move an existing Drupal site to Lifna Cloud in four steps: connect the repository, push the data with DDEV, check it on a preview, then go live."
    :assets="['resources/css/app.css', 'resources/js/marketing.js']" :nav="$nav" :sign-in="route('login')" :cta="['Start free', route('register')]" :footer-links="[
        ['Privacy', route('privacy')],
        ['Terms', route('terms')],
        ['DPA', route('dpa')],
        ['Subprocessors', route('subprocessors')],
        ['Pilot', 'https://pilot.lifna.io'],
    ]" :schema="[
        '@type' => 'HowTo',
        'name' => 'Move a Drupal site to Lifna Cloud',
        'step' => array_map(fn($s) => ['@type' => 'HowToStep', 'name' => $s['tab'], 'text' => $s['lead']], $migrate['steps']),
    ]">
    <x-marketing.hero eyebrow="Migrate" title="Move your Drupal site in four steps."
        lead="Bring the repository, the database and the files. Check everything on a preview before your domain moves."
        note="{{ $price }} a site a month, with a {{ $trialDays }}-day free trial.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Start the move</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('docs.setting-up-a-site')">Read the guide</x-lifna::button>
        </x-slot:actions>
        <div class="mt-14">
            <x-marketing.walkthrough :w="$migrate" />
        </div>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="before" title="Before you start"
        intro="Check these on your current site. Most Drupal projects already meet them.">
        <x-marketing.table :cols="['Check', 'What to confirm']" :rows="$before" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="agencies" title="Moving many sites?" alt>
        <p class="mt-4 max-w-xl text-[15px] leading-relaxed text-fg-muted">Agencies with several client sites can register interest. We will help plan the order
            and the cut-over.</p>
        <x-lifna::button variant="secondary" :href="route('interest.create')" class="mt-4">Register interest</x-lifna::button>
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
    <x-marketing.hub-footer :groups="app(\App\Services\MarketingPages::class)->groups()" />
</x-marketing.layout>
