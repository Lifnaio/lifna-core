@php
    $previewEnvs = config('lifna.max_preview_environments');

    $costs = [
        ['cells' => ['The server', 'The cloud provider, or Lifna if we create it', 'Size and region, not the number of sites on it']],
        ['cells' => ['The Lifna subscription', 'Lifna', 'How many servers Lifna manages']],
        ['cells' => ['Domains', 'Your registrar', 'How many you own']],
        ['cells' => ['Outside services', 'Whoever you choose', 'Email volume, a CDN, paid modules or fonts']],
        ['cells' => ['Your own time', 'You', 'Reviewing updates, building features and answering editors']],
    ];

    $save = [
        [
            'title' => 'Put small sites together',
            'text' => 'You pay for a server whether it is busy or idle. Several quiet sites on one server cost far less each than one server per site.',
        ],
        [
            'title' => 'Start small and measure',
            'text' => 'Moving up a size takes minutes. Guessing high costs you every month. Check the server’s memory after a normal week before you decide.',
        ],
        [
            'title' => 'Delete finished previews',
            'text' => "Previews don’t add to the subscription, but they use the same server’s memory and disk. A site can have up to {$previewEnvs}, and needs that many only occasionally.",
        ],
        [
            'title' => 'Cache before you upgrade',
            'text' =>
                'Drupal can serve most anonymous pages from cache. If a site feels slow, look for pages that can’t be cached before you buy a bigger server.',
        ],
        [
            'title' => 'Keep the database lean',
            'text' => 'Old revisions, log entries and form submissions grow quietly, and make every backup and preview larger.',
        ],
        ['title' => 'Separate the busy one', 'text' => 'If one site needs most of the server, give it its own. The others can then share something smaller.'],
    ];

    $options = [
        ['Who owns the server', 'You choose it; it runs only your sites', 'You', 'The host'],
        ['What you usually pay for', 'The server, plus a subscription by number of servers', 'The server', 'Each site, often by visits or storage'],
        ['Several sites on one server', 'Yes', 'Yes, if you set it up', 'Usually a separate plan each'],
        ['Server updates and backups', 'Set up and run for you', 'Your job', 'The host’s job'],
        ['Previews and Git deploys', 'Included', 'Build your own', 'Often on higher plans'],
        ['Someone to call at 3 am', 'No round-the-clock support in the standard service', 'You', 'Often, at a price'],
    ];

    $faq = [
        [
            'Is Lifna the cheapest way to host Drupal?',
            'Not always. If you are happy running a server yourself, the server is all you pay for. For one small site, a basic PHP hosting account may cost less, though you would give up previews, Git deploys and tested updates.',
        ],
        [
            'Why don’t you charge by visits?',
            'Visits don’t cost us anything when the server is yours. The limit that matters is what the server can handle, so that is what Lifna shows you.',
        ],
        [
            'What size of server does Drupal need?',
            'Lifna offers sizes with at least 4 GB of memory. Beyond that it depends on how many environments you run and how much traffic can’t be cached, so measure rather than guess.',
        ],
        ['What will it cost me?', 'Add the server’s price to your plan. We are finalising plan prices and will publish them on the pricing page.'],
    ];
    if (app(\App\Services\MarketingOffer::class)->pricesConfirmed()) {
        $faq[3][1] = 'Add the server’s price to your plan. Both are shown before you create anything, and the plans are on the pricing page.';
    }
@endphp
<x-marketing.page current="marketing.affordable" crumb="Affordable Drupal hosting" checked="2026-12-21"
    title="Affordable Drupal Hosting: What You Pay For | Lifna Cloud"
    description="Where the money goes when you host Drupal, six ways to spend less without cutting backups or updates, and when Lifna is not the cheapest choice.">
    <x-marketing.hero eyebrow="Affordable Drupal hosting" title="Pay for a server, not for every visitor."
        lead="Drupal hosting gets expensive when each site has its own plan and each busy month moves you up a tier. Put your sites on a server of your own, and the cost follows the server you choose.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('pricing')">See the plans</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('marketing.providers')">Choose a provider</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="costs" title="Where the money goes"
        intro="The last row is the one most comparisons leave out, and often the largest.">
        <x-marketing.table :cols="['Cost', 'Who you pay', 'What changes it']" :rows="$costs" />
        <x-marketing.cost-link />
    </x-marketing.section>

    <x-marketing.section :n="2" id="spend-less" title="Six ways to spend less" alt>
        <x-marketing.features :items="$save" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="compare" title="Three ways to host Drupal"
        intro="A general comparison, not a claim about any one company. Check the plan you are considering.">
        <x-marketing.compare-table :cols="['', 'Lifna', 'A server you run yourself', 'Traditional managed hosting']" :rows="$options" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
