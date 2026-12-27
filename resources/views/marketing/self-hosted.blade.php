@php
    $offer = app(\App\Services\MarketingOffer::class);

    $jobs = [
        ['Patch the operating system', 'Weekly, and at once for serious flaws', 'Daily Ubuntu security updates, with a restart when needed'],
        ['Patch PHP and the web server', 'When a release comes out', 'New images, checked for health and rolled back if a site doesn’t come up'],
        ['Patch Drupal', 'When an advisory is published', 'A nightly check and a tested pull request'],
        ['Run cron', 'Every few minutes', 'Every 15 minutes on production, plus your own schedules'],
        ['Back up off the server', 'Daily, and before each change', 'Nightly and before production deploys, encrypted'],
        ['Test a restore', 'Every few months', 'You press Restore on a test environment and check the result'],
        ['Renew certificates', 'Before they expire', 'Issued and renewed automatically'],
        ['Watch disk and memory', 'All the time', 'Reported by the agent, with an alert when either runs high'],
    ];

    $licences = [
        ['cells' => ['Lifna Pod', 'The agent on each server', 'MIT'], 'status' => 'available'],
        ['cells' => ['Lifna CLI', 'Shell, Drush and data from your terminal', 'MIT'], 'status' => 'available'],
        ['cells' => ['DDEV add-on', 'ddev pull lifna and ddev push lifna', 'MIT'], 'status' => 'available'],
        ['cells' => ['Lifna Core', 'The dashboard, API and scheduler', 'Apache 2.0'], 'status' => 'available'],
    ];

    $faq = [
        [
            'Can I run the whole of Lifna myself?',
            'You can, if you’re comfortable running a Laravel app. Lifna Core is open source under Apache 2.0, and its repository has a self-hosting guide that says what works today and what doesn’t yet. There are no tagged releases or one-command installer so far. The licence doesn’t cover the Lifna name or logo.',
        ],
        [
            'Would a self-hosted copy have limits?',
            'We don’t plan any artificial ones. It won’t include support, and you would run Lifna’s own updates and backups as well as your sites.',
        ],
        [
            'Is it worth it for one site?',
            'Probably not. Running the control panel as well as the site gives you two things to maintain. It makes more sense for agencies, hosts and organisations that must keep everything in-house.',
        ],
        [
            'What if I just want a server of my own?',
            'Use Lifna Cloud. It creates a server at Hetzner that runs only your sites, and you never run the software that manages it.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.self-hosted" crumb="Self-hosted Drupal management" checked="2026-12-21"
    title="Self-Hosted Drupal: Manage Your Own Servers | Lifna Cloud"
    description="The regular jobs that come with hosting Drupal yourself, which ones Lifna can take on, and how far along running the Lifna platform on your own servers is.">
    <x-marketing.hero eyebrow="Self-hosted Drupal management" title="Host Drupal yourself, and hand over the chores."
        lead="Installing Drupal on a server takes an afternoon. Looking after it goes on for years. Let Lifna Cloud set up a server for you and take on the routine Drupal work or, in time, run Lifna itself on your own infrastructure.">
        <x-slot:actions>
            <x-lifna::button size="lg" href="#jobs">See the jobs</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" href="https://lifna.io/open-source/">Read about the code</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="jobs" title="The jobs that come with a server"
        intro="If you self-host without Lifna, this is a fair checklist to give whoever is responsible.">
        <x-marketing.compare-table :cols="['Job', 'How often', 'With Lifna']" :rows="$jobs" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="two-ways" title="Managed for you, or run by you" alt>
        <x-marketing.features :columns="2" :items="[
            [
                'title' => 'A server for you, managed from Lifna Cloud',
                'text' => 'Lifna creates it at Hetzner for your sites only. We run the dashboard and scheduler that deploy, update and back up your sites.',
                'status' => $offer->status('lifna_created_server'),
            ],
            [
                'title' => 'Your server, running Lifna too',
                'text' => 'You install Lifna Core and connect servers to it. Nothing depends on us, and nobody at Lifna is watching it for you.',
                'status' => $offer->status('self_hosted_core'),
            ],
        ]" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="licences" title="What you can read and reuse now">
        <x-marketing.table :cols="['Part', 'What it is', 'Licence', 'Status']" :rows="$licences" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
