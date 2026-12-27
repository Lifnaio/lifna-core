@php
    $regions = [
        ['cells' => ['Germany', 'Falkenstein and Nuremberg', 'Visitors in the UK and Europe']],
        ['cells' => ['Finland', 'Helsinki', 'Visitors in northern and eastern Europe']],
        ['cells' => ['United States', 'Ashburn, Virginia and Hillsboro, Oregon', 'Visitors in North America']],
        ['cells' => ['Singapore', 'Singapore', 'Visitors in Asia and Australia']],
    ];

    $how = [
        ['title' => 'Lifna creates it', 'text' => 'Pick a region and a size. The server is created at Hetzner Cloud and joins your workspace by itself.'],
        ['title' => 'It runs only your sites', 'text' => 'Put as many of your own sites on it as it has room for. Nobody else’s site shares it.'],
        ['title' => 'One bill', 'text' => 'You pay Lifna for the server, at the price you saw before ordering. There is no Hetzner account to open.'],
        ['title' => 'Backed up twice', 'text' => 'Hetzner keeps daily copies of the whole server for 7 days, and Lifna backs up each site away from it.'],
    ];

    $faq = [
        ['Can I put different sites in different regions?', 'Yes. Each server has its own region, and you choose the server when you create a site.'],
        [
            'Can I change region later?',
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
        ['Is there a region in the UK?', 'No. Hetzner has none. Germany is the nearest, and is close enough that UK visitors are unlikely to notice.'],
        [
            'Can I bring my own server, or use another provider?',
            'Not on Lifna Cloud. Every server is created at Hetzner, so each one is set up the same way. To use your own machines, you can run Lifna Core yourself.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.providers" crumb="Drupal on Hetzner" checked="2026-12-25" title="Drupal Hosting on Hetzner Cloud | Lifna Cloud"
    description="Run Drupal on a Hetzner Cloud server that Lifna creates and sets up. See the regions, how to choose a size, and what Lifna does to the server.">
    <x-marketing.hero eyebrow="Drupal on Hetzner" title="Your own Hetzner server, set up for Drupal."
        lead="Hetzner gives you a lot of server for the money. Lifna creates one for your sites, sets it up for Drupal, and keeps it backed up and updated.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('pricing')">See the plans</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-25" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="how" title="How it works">
        <x-marketing.features :columns="2" :items="$how" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="regions" title="Choosing a region" alt
        intro="The order form always shows the regions and sizes available at that moment.">
        <x-marketing.table :cols="['Country', 'Where', 'A good choice for']" :rows="$regions" />
        <x-marketing.prose :paragraphs="[]" :link="['Hetzner’s own list of locations', 'https://docs.hetzner.com/cloud/general/locations/']" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="size" title="Choosing a size">
        <x-marketing.prose :paragraphs="[
            'Lifna offers x86 servers with at least 4 GB of memory. Memory is usually what a Drupal server runs short of first, because each environment runs PHP and each site runs a database.',
            'Count environments rather than sites. A site with production, a test copy and two previews is four Drupal installations, on one server unless you keep the test copies on a second. By default each may use up to 2 GB before it is stopped from taking more.',
            'Start with a modest size, run a normal week, then look at the peaks. It can move up later.',
        ]" :link="['How a server grows', route('marketing.cloud') . '#growing']" />
        <x-marketing.cost-link />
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
        ]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
