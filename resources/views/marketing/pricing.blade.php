@php
    $offer = app(\App\Services\MarketingOffer::class);
    $confirmed = $offer->pricesConfirmed();
    $previewEnvs = config('lifna.max_preview_environments');
    $fits = ['Starter' => 'One site you look after', 'Team' => 'An organisation with a few sites', 'Agency' => 'A portfolio of client sites'];

    $tiers = array_map(
        fn(array $plan): array => [
            'name' => $plan['label'],
            'price' => $plan['price'],
            'per' => $plan['pence'] === null ? 'a month for the workspace' : 'a month for the workspace, plus your server',
            'featured' => $plan['label'] === 'Team',
            'cta' => $confirmed ? ['Create an account', route('register')] : ['Register interest', route('interest.create')],
            'list' => array_values(
                array_filter([$plan['sites'] === 1 ? 'One production site' : "Up to {$plan['sites']} production sites", $fits[$plan['label']] ?? null]),
            ),
        ],
        $offer->plans(),
    );

    $included = [
        ['title' => 'Git deploys', 'text' => 'Deploy from GitHub, with a log of every step. Production waits for you by default.'],
        [
            'title' => 'Test and preview environments',
            'text' => "Up to {$previewEnvs} for each site. They use your server’s capacity, not your plan’s allowance.",
        ],
        ['title' => 'Security updates', 'text' => 'A check every night, and a tested pull request when one is needed.'],
        ['title' => 'Backups', 'text' => 'Every night and before production deploys, encrypted, with restore from the dashboard.'],
        ['title' => 'Monitoring', 'text' => 'PHP errors, response times, Drupal logs and server capacity.'],
        ['title' => 'Developer tools', 'text' => 'The DDEV add-on, command line and MCP server.'],
    ];

    $bills = [
        ['cells' => ['Lifna subscription', 'Lifna', 'The software that builds, deploys, backs up and updates your sites', 'Number of production sites']],
        [
            'logos' => ['hetzner', 'digitalocean'],
            'cells' => [
                'Server',
                'The cloud provider. If Lifna creates the server, you pay Lifna for it, with a management fee',
                'The machine your sites run on, and the provider’s own backups, which are included when Lifna creates it',
                'Size and region',
            ],
        ],
        ['cells' => ['Everything else', 'Whoever you choose', 'Domains, a CDN, email in volume, paid modules', 'What you use']],
    ];

    $faq = [
        ...$confirmed ? [] : [['When will prices be published?', 'When they are final. Register interest if you would like to hear about it.']],
        ['What counts as a production site?', 'A Drupal site with a live environment. Its test and preview environments don’t count.'],
        [
            'Do you limit visits or bandwidth?',
            'No. Your server’s capacity is the limit, and Lifna shows you how much of it is in use. Your cloud provider may charge for traffic above its own allowance.',
        ],
        [
            'Why is the server separate?',
            'So you can see what it costs, choose its size and share it between sites. It also means your sites aren’t tied to one supplier’s machines.',
        ],
        [
            'I already pay Lifna for a site. What changes?',
            'Nothing changes silently. We will contact existing customers before anything about their subscription changes.',
        ],
    ];

    $title = 'Lifna Cloud Pricing: Plans by Number of Drupal Sites';
    $description =
        'How Lifna Cloud plans work: a workspace subscription by number of production Drupal sites, with your cloud server paid for separately and no charge per visit.';
    // An offer without a price is invalid, so search engines get none until the prices are final.
    $offers = $offer->structuredOffers();
@endphp
<x-marketing.page current="pricing" crumb="Pricing" :title="$title" :description="$description" :schema="$offers ? ['@type' => 'Product', 'name' => 'Lifna Cloud', 'description' => $description, 'offers' => $offers] : null">
    <x-marketing.hero eyebrow="Pricing" title="One subscription for your workspace. Your server, at its own price."
        lead="Plans are based on how many production sites you run. The server is a separate cost that you choose and can see." :note="$confirmed ? null : 'We are finalising the prices. The plans below show how they will work.'" />

    <x-marketing.section :n="1" id="plans" title="Plans">
        <x-marketing.tiers :items="$tiers" />
        <p class="mt-8 max-w-2xl text-sm text-fg-muted">More than {{ max(array_column($offer->plans(), 'sites')) }} sites? <a
                href="{{ route('interest.create') }}" class="text-fg underline decoration-line-strong underline-offset-4 hover:decoration-fg">Tell us about
                them</a>.</p>
    </x-marketing.section>

    <x-marketing.section :n="2" id="included" title="In every plan" alt>
        <x-marketing.features :items="$included" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="bills" title="Who bills you for what">
        <x-marketing.table :cols="['Cost', 'Who you pay', 'What it covers', 'What changes it']" :rows="$bills" />
        <x-marketing.prose :paragraphs="['Hetzner Cloud lists its prices in euros and DigitalOcean in US dollars, so an estimate in pounds moves with the exchange rate.']" :link="['What makes Drupal hosting cheap or expensive', route('marketing.affordable')]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
