@php
    $previewEnvs = config('lifna.max_preview_environments');

    $day = [
        ['title' => 'Pull a site to your laptop', 'text' => 'ddev pull lifna brings the database and files into your DDEV project.', 'status' => 'available'],
        ['title' => 'Push a branch', 'text' => 'Give it a preview and send the link, instead of describing the change in an email.', 'status' => 'available'],
        [
            'title' => 'Run Drush from your terminal',
            'text' => 'lifna drush runs a command in any environment, and lifna shell opens a shell in one.',
            'status' => 'available',
        ],
        [
            'title' => 'Read what went wrong',
            'text' => 'Build output, PHP errors and Drupal’s own log are in one place for every site.',
            'status' => 'available',
        ],
        [
            'title' => 'Merge security updates',
            'text' => 'Each site is checked every night, and an update arrives as a tested pull request.',
            'status' => 'available',
        ],
        [
            'title' => 'Work with an AI assistant',
            'text' => 'The MCP server lets an assistant you choose look after sites, with the access you give it.',
            'status' => 'available',
        ],
    ];

    $grow = [
        ['Just you, a few small sites', 'One server for all of them', 'Personal workspace'],
        ['One site gets busy', 'A second server for that site', 'Personal workspace'],
        ['Someone helps you', 'The same servers', 'A team, with a role for each person'],
        ['A customer wants to own the hosting', 'A server in their provider account', 'A team of its own, which you can both use'],
    ];

    $faq = [
        ['Do I pay more for each site I take on?', 'No. A plan covers a number of servers. Another site on a server with room costs nothing more from Lifna.'],
        [
            'How many sites fit on one server?',
            'It depends on traffic, size and how many environments you keep. Lifna shows each server’s memory, CPU and disk, so you can see how much room is left.',
        ],
        ['Do I need to know Docker?', 'No. Lifna builds and runs the containers. You choose a PHP version, a branch and when to deploy.'],
        [
            'What if I stop freelancing?',
            'Export each site’s code, database and files, or hand its server over. It is ordinary Composer-based Drupal, so another developer can take it on.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.freelancers" crumb="For freelancers and developers" checked="2026-12-23"
    title="Drupal Hosting for Freelancers and Developers | Lifna Cloud"
    description="Look after several Drupal sites on one server, from Git, DDEV and the terminal. What a working day looks like, and how the set-up grows with you.">
    <x-marketing.hero eyebrow="Drupal hosting for freelancers and developers" title="Look after ten Drupal sites without becoming the sysadmin."
        lead="Put your sites on one server and work the way you already do: branches in Git, DDEV on your laptop and Drush in the terminal. Lifna handles the containers, certificates, backups and patches.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('docs.index')">Read the docs</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-23" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="day" title="A working day">
        <x-marketing.features :items="$day" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="grow" title="How it grows" alt
        intro="You can start with one server and one workspace, and change either later.">
        <x-marketing.compare-table :cols="['When', 'Servers', 'Workspace']" :rows="$grow" />
        <x-marketing.cost-link />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
