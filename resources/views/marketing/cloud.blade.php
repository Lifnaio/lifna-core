@php
    $offer = app(\App\Services\MarketingOffer::class);

    $parts = [
        ['cells' => ['Router', 'Receives visitors, redirects to HTTPS and renews certificates', 'one per server']],
        ['cells' => ['Drupal container', 'PHP, the web server and your code, with its own memory limit', 'one per environment']],
        ['cells' => ['Database', 'MariaDB, reachable only from that site’s private network', 'one server per site']],
        ['cells' => ['Services', 'Redis, Meilisearch or RabbitMQ, when a site needs them', 'optional']],
        ['cells' => ['Lifna agent', 'Collects signed jobs from Lifna and reports the server’s health', 'one per server']],
        ['cells' => ['Backups', 'Encrypted on the server, then stored away from it', 'outside the server']],
    ];

    $compare = [
        ['Where a site runs', 'On one cloud server', 'Across several servers behind a load balancer'],
        ['When traffic grows', 'Move to a bigger server; its sites are offline for a few minutes', 'Add more web servers'],
        [
            'If a server fails',
            'The site is down until the server is back or the backup is restored elsewhere',
            'Other servers can keep serving, if the database is replicated too',
        ],
        ['What you have to run', 'Nothing beyond Drupal', 'Shared file storage, database replication and cache invalidation'],
        ['Good for', 'Most organisation, charity, campaign and business sites', 'Sites where minutes of downtime cost more than the extra engineering'],
    ];

    $faq = [
        [
            'Does Lifna scale my site automatically?',
            'It can move a server to a larger size automatically if you turn that on, within a limit and at an hour you choose. It does not spread one site over several servers.',
        ],
        [
            'Is this shared hosting?',
            'No. Your server runs only your sites. Several of your own sites can share it, each in separate containers on its own private network.',
        ],
        [
            'Can one busy site slow the others down?',
            'Each environment has a memory limit, so one cannot take all the memory. CPU and disk are still shared, so give a very busy site its own server.',
        ],
        [
            'Do I need a CDN as well?',
            'Not to begin with. Drupal’s own page cache handles anonymous traffic well. Consider a CDN when visitors are far from your server’s region or you serve large media.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.cloud" crumb="Drupal cloud hosting" checked="2026-12-21" title="Drupal Cloud Hosting: How It Runs on One Server | Lifna Cloud"
    description="What Drupal cloud hosting means on Lifna: containers on a cloud server of your own, what runs where, how it grows, and when you need a cluster instead.">
    <x-marketing.hero eyebrow="Drupal cloud hosting" title="Drupal on a cloud server, without a cluster to run."
        lead="“Cloud hosting” can mean anything from one virtual server to a fleet of them. Lifna runs each site in containers on one server that is only yours. This page shows what is on that server, and when one is not enough.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('marketing.providers')">Compare providers</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="parts" title="What runs on the server">
        <x-marketing.table :cols="['Part', 'What it does', 'How many']" :rows="$parts" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="one-or-many" title="One server or a cluster?" alt
        intro="Lifna does the first column. If your site belongs in the second, choose a platform built for it.">
        <x-marketing.compare-table :cols="['', 'One server, as on Lifna', 'A cluster']" :rows="$compare" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="growing" title="Growing without moving">
        <x-marketing.features :items="[
            [
                'title' => 'See what is in use',
                'text' => 'CPU, memory and disk for the server, with averages and peaks over the last day.',
                'status' => 'available',
            ],
            [
                'title' => 'Move to a bigger size',
                'text' => 'Resize a server Lifna created, from the dashboard. Its sites are offline for a few minutes while it restarts.',
                'status' => 'available',
            ],
            ['title' => 'Resize automatically', 'text' => 'Set the largest size you will pay for and the hour it may happen.', 'status' => 'available'],
            [
                'title' => 'Uptime checks',
                'text' => 'Know when a site stops answering, and whether the site or the server is the cause.',
                'status' => $offer->status('uptime_checks'),
            ],
            ['title' => 'Errors and slow pages', 'text' => 'PHP errors grouped by cause, next to response times for each page.', 'status' => 'available'],
            ['title' => 'Several servers for one site', 'text' => 'Load balancing and a replicated database.', 'status' => 'not-offered'],
        ]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
