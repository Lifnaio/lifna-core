@php
    $offer = app(\App\Services\MarketingOffer::class);

    $needs = [
        ['cells' => ['Operating system', 'A fresh Ubuntu 22.04 or 24.04, 64-bit x86']],
        ['cells' => ['Access', 'Root, once, to run the install command']],
        ['cells' => ['Size', '2 vCPU and 4 GB of memory is the smallest that runs Drupal well']],
        ['cells' => ['Network', 'Web ports 80 and 443 open to the internet, and connections out allowed']],
        ['cells' => ['Nothing else on it', 'Lifna installs Docker and takes over the web ports, so another web server would get in the way']],
    ];

    $steps = [
        ['Create the server', 'At any provider, or on hardware you own. The account and the bill stay yours.'],
        ['Add it in Lifna', 'Choose “Connect your own” and Lifna gives you a command that works once.'],
        ['Run the command', 'As root. It installs Docker and the Lifna agent, and opens only the web ports.'],
        ['Put a site on it', 'It appears in your list of servers, usually within a minute, and you can choose it for a new or imported site.'],
    ];

    $who = [
        ['Paying for it', 'You pay your provider directly', 'You pay Lifna for the server on a separate line'],
        ['Whose account', 'Yours', 'Lifna’s, for your sites only'],
        ['Changing its size', 'You, with your provider', 'From Lifna'],
        ['Where it can be', 'Anywhere that offers Ubuntu', 'Hetzner Cloud and DigitalOcean regions'],
        ['What Lifna does on it', 'The same', 'The same'],
    ];

    $faq = [
        [
            'Can I connect a server that already runs websites?',
            'Not safely. The agent takes over the web ports and expects a fresh server. Start a new one, move the sites over, then switch the old one off.',
        ],
        [
            'Does it work with AWS, Google Cloud or a dedicated machine?',
            'Yes, as long as it is an x86 server with a fresh Ubuntu and a public address. Lifna can’t create or resize those for you.',
        ],
        [
            'Can Lifna log in to my server?',
            'No. The agent connects out to Lifna and accepts a fixed list of signed jobs. None of them opens a shell on the host. Its code is public under the MIT licence.',
        ],
        [
            'What happens if I disconnect it?',
            'The sites keep running, and Lifna stops deploying, backing up and monitoring them. Export each site first, and decide who will look after it.',
        ],
        ['Does my own server count towards the plan?', 'Yes. A plan covers a number of servers, wherever they are. Websites on them are not counted.'],
    ];
@endphp
<x-marketing.page current="marketing.own-server" crumb="Connect your own server" checked="2026-12-23"
    title="Drupal Hosting on Your Own Server: Connect It | Lifna Cloud"
    description="Connect an Ubuntu server from any provider to Lifna with one command, and run several Drupal sites on it. What it needs, what changes and who pays.">
    <x-marketing.hero eyebrow="Bring your own server" title="Keep your server. Skip the server work."
        lead="If you already have a provider, a discount or a machine you like, connect it. Lifna sets it up for Drupal, then deploys, backs up and watches the sites you put on it.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register', ['provider' => 'manual'])">Connect a server</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('marketing.providers')">Have Lifna create one</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-23" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="needs" title="What the server needs">
        <x-marketing.table :cols="['', 'Requirement']" :rows="$needs" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="connect" title="Connecting it" alt>
        <x-marketing.features :columns="2" :items="array_map(fn(array $step): array => ['title' => $step[0], 'text' => $step[1]], $steps)" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="compare" title="Yours, or one Lifna creates?"
        intro="Both run the same agent and get the same care. The difference is who holds the account.">
        <x-marketing.compare-table :cols="['', 'Your own server', 'Created by Lifna']" :rows="$who" />
        <x-marketing.cost-link provider="own" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
