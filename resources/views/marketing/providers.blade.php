@php
    $offer = app(\App\Services\MarketingOffer::class);

    $support = [
        [
            'logos' => ['hetzner'],
            'cells' => ['Hetzner Cloud', 'Lifna creates the server and it joins your workspace by itself'],
            'status' => $offer->status('lifna_created_server'),
        ],
        [
            'logos' => ['digitalocean'],
            'cells' => ['DigitalOcean', 'Lifna creates the Droplet and it joins your workspace by itself'],
            'status' => $offer->status('lifna_created_server'),
        ],
        [
            'logos' => ['hetzner', 'digitalocean'],
            'cells' => ['Your own Hetzner or DigitalOcean account', 'Lifna creates servers in your account, and the provider bills you'],
            'status' => $offer->status('own_provider_account'),
        ],
        [
            'cells' => [
                'A server you create at any provider',
                'Fresh Ubuntu 22.04 or 24.04 with root access. One command connects it, and the provider bills you',
            ],
            'status' => $offer->status('own_server'),
        ],
        ['logos' => ['aws'], 'cells' => ['Amazon Web Services', 'Create servers in your AWS account'], 'status' => $offer->status('aws')],
        ['logos' => ['google-cloud'], 'cells' => ['Google Cloud', 'Create servers in your Google Cloud account'], 'status' => $offer->status('google_cloud')],
    ];

    $compare = [
        [
            'Where the servers are',
            ['Germany (Falkenstein, Nuremberg), Finland (Helsinki), USA (Ashburn, Hillsboro) and Singapore', 1],
            ['North America, London, Amsterdam, Frankfurt, Singapore, Bangalore and Sydney', 2],
        ],
        ['A server in the UK', 'No', 'Yes, in London'],
        ['Provider’s own currency', 'Euros', 'US dollars'],
        ['Provider backup charge', '20% on top of the server', '30% on top of the server'],
        [
            'A good reason to pick it',
            'Your visitors are in Europe and you want the most server for the money',
            'You need London or Sydney, or your team already uses DigitalOcean',
        ],
        ['A reason to pick the other', 'You need the data in the UK', 'Cost matters more than having a particular city'],
    ];

    $sources = [
        ['Hetzner Cloud locations', 'https://docs.hetzner.com/cloud/general/locations/', '2026-12-21'],
        ['DigitalOcean Droplet availability', 'https://docs.digitalocean.com/products/droplets/details/availability/', '2026-12-21'],
    ];

    $faq = [
        [
            'Can I put different sites with different providers?',
            'Yes. Each server has its own provider and region, and you choose the server when you create a site.',
        ],
        [
            'Can I change provider later?',
            'Yes, by moving sites to a new server. Today Lifna’s team does that move for you, so ask support before you order the replacement.',
        ],
        [
            'Which region should I pick?',
            'The one nearest most of your visitors, unless a contract or policy says where the data must be. In that case the policy decides.',
        ],
        [
            'Does choosing a region settle data residency?',
            'It settles where the server is. Backups, email and other services may be elsewhere, so check the subprocessors list and your own contracts too.',
        ],
        [
            'When will AWS and Google Cloud be ready?',
            'Creating servers there from Lifna is planned, without a date. Until then, you can create an x86 Ubuntu server there yourself and connect it. If you need one of them, register your interest so we know which to build first.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.providers" crumb="Cloud providers" checked="2026-12-21" title="Drupal Hosting on Hetzner or DigitalOcean | Lifna Cloud"
    description="Run Drupal on Hetzner Cloud or DigitalOcean with Lifna. Compare regions, currency and backups, and see where own accounts, AWS and Google Cloud stand.">
    <x-marketing.hero eyebrow="Cloud providers" title="Run Drupal on Hetzner or DigitalOcean."
        lead="Drupal itself doesn’t mind which provider it runs on. Your visitors, your contracts and your finance team might. Here is what differs, and what Lifna supports today.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('interest.create')">Ask for a provider</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="supported" title="What is supported">
        <x-marketing.table :cols="['Provider', 'How it works', 'Status']" :rows="$support" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="compare" title="Hetzner or DigitalOcean?" alt
        intro="Both run Lifna in exactly the same way. The order form always shows the regions and sizes available at that moment.">
        <x-marketing.compare-table :cols="['', 'Hetzner Cloud', 'DigitalOcean']" :logos="[1 => 'hetzner', 2 => 'digitalocean']" :rows="$compare" :sources="$sources" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="size" title="Choosing a size">
        <x-marketing.prose :paragraphs="[
            'Lifna offers x86 servers with at least 4 GB of memory. Memory is usually what a Drupal server runs short of first, because each environment runs PHP and each site runs a database.',
            'Count environments rather than sites. A site with production, a test copy and two previews is four Drupal installations on the same server. By default each may use up to 2 GB before it is stopped from taking more.',
            'Start with a modest size, run a normal week, then look at the peaks. A server that Lifna created can move up later.',
        ]" :link="['How a server grows', route('marketing.cloud') . '#growing']" />
        <x-marketing.cost-link provider="hetzner" />
    </x-marketing.section>

    <x-marketing.section :n="4" id="security" title="What Lifna does to the server" alt>
        <x-marketing.features :items="[
            ['title' => 'Connects outwards only', 'text' => 'The agent calls Lifna. Nothing on the server listens for Lifna.', 'status' => 'available'],
            [
                'title' => 'Accepts signed jobs',
                'text' => 'Each job is signed and comes from a fixed list. None of them opens a shell on the host.',
                'status' => 'available',
            ],
            [
                'title' => 'Turns on security updates',
                'text' => 'Ubuntu installs them daily, and restarts at 04:00 server time if one needs it.',
                'status' => 'available',
            ],
            [
                'title' => 'Tightens SSH',
                'text' => 'Turns off password logins once a key is in place, and blocks repeated failed attempts.',
                'status' => 'available',
            ],
            [
                'title' => 'Keeps sites apart',
                'text' => 'Each site has its own private network, so sites on one server can’t reach each other.',
                'status' => 'available',
            ],
            ['title' => 'Lets you disconnect', 'text' => 'Remove the agent and the sites already on the server keep running.', 'status' => 'available'],
        ]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
