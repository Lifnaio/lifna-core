@php
    // Every number comes from config/lifna.php, the same values billing charges.
    $money = fn(int $pence) => '£' . rtrim(rtrim(number_format($pence / 100, 2), '0'), '.');
    $price = $money(config('lifna.base_price_pence'));
    $trialDays = config('lifna.free_trial_days');
    $visits = number_format(config('lifna.usage_limits.visits'));
    $previewEnvs = config('lifna.max_preview_environments');
    $storageGb = (int) round(config('lifna.storage.included_mb') / 1024);
    $blockGb = (int) round(config('lifna.storage.block_mb') / 1024);
    $managementPercent = rtrim(rtrim(number_format(config('lifna.server_billing.management_percent'), 1), '0'), '.');
    $managementMinimum = $money(config('lifna.server_billing.management_minimum_pence'));

    $nav = [
        ['Migrate', route('migrate'), false],
        ['Features', route('welcome') . '#features', false],
        ['Security', 'https://lifna.io/security-updates/', false],
        ['Pricing', route('pricing'), true],
        ['Agencies', route('welcome') . '#agencies', false],
        ['Docs', route('docs.index'), false],
    ];

    $tiers = [
        [
            'name' => 'Shared',
            'price' => $price,
            'per' => 'a site a month',
            'featured' => true,
            'cta' => ['Start free', route('register')],
            'list' => [
                "{$trialDays}-day free trial",
                "Live, test and up to {$previewEnvs} preview environments",
                "{$storageGb} GB of database and files, {$visits} visits a month",
                'Nightly security updates and verified backups',
            ],
        ],
        [
            'name' => 'Dedicated',
            'price' => "+{$managementPercent}%",
            'per' => "on the server’s cost, at least {$managementMinimum} a month",
            'cta' => ['Create an account', route('register')],
            'list' => [
                'A server at Hetzner or DigitalOcean, in the region you choose, for your sites only',
                'Lifna runs the platform on it',
                'Everything in Shared, for every site on it',
            ],
        ],
        [
            'name' => 'Self-hosted Lifna Core',
            'price' => 'Free',
            'per' => 'open source, planned',
            'cta' => ['Managed or self-hosted', 'https://lifna.io/managed-or-self-hosted/'],
            'list' => ['Install the platform on your own infrastructure', 'Single organisation or multi-tenant for agencies and hosts', 'No artificial limits'],
        ],
    ];

    $addons = [
        [
            'cells' => ['Extra storage', "{$blockGb} GB more database and files", $money(config('lifna.storage.block_price_pence')) . ' / month'],
            'status' => 'available',
        ],
        [
            'cells' => [
                'Extra visits',
                number_format(config('lifna.visitors.block_size')) . ' more visits a month',
                $money(config('lifna.visitors.block_price_pence')) . ' / month',
            ],
            'status' => 'available',
        ],
        [
            'cells' => ['Meilisearch', 'Search server for the site', $money(config('lifna.meilisearch.price_pence')) . ' / site / month'],
            'status' => 'available',
        ],
        [
            'cells' => ['RabbitMQ', 'Message broker for Drupal queues', $money(config('lifna.rabbitmq.price_pence')) . ' / site / month'],
            'status' => 'available',
        ],
        ['cells' => ['Redis', 'Cache for the site', 'included'], 'status' => 'available'],
        [
            'cells' => ['Agency seats', 'Team members on an agency account', $money(config('lifna.agency_seat_price_pence')) . ' / seat / month'],
            'status' => 'available',
        ],
    ];

    $faq = [
        ['Do I need a card for the trial?', "No. Every account starts with a {$trialDays}-day free trial."],
        [
            'What happens if a site goes over its allowance?',
            'Cloud warns you when storage gets close to the allowance, and you can add storage or visits in blocks.',
        ],
        ['Is a dedicated server worth it?', 'When you run several busy sites, or need them kept apart from other customers.'],
        ['Is self-hosting a paid add-on?', 'No. Self-hosting Lifna Core will be free and open source. It is planned, not available yet.'],
    ];
@endphp
<x-marketing.layout product="Cloud" title="Drupal Hosting Pricing: {{ $price }} a Site a Month | Lifna Cloud"
    description="Managed Drupal hosting from {{ $price }} a site a month, with a {{ $trialDays }}-day free trial. Dedicated servers at cost plus {{ $managementPercent }}%."
    :assets="['resources/css/app.css', 'resources/js/marketing.js']" :nav="$nav" :sign-in="route('login')" :cta="['Start free', route('register')]" :footer-links="[
        ['Privacy', route('privacy')],
        ['Terms', route('terms')],
        ['DPA', route('dpa')],
        ['Subprocessors', route('subprocessors')],
        ['Pilot', 'https://pilot.lifna.io'],
    ]" :schema="[
        '@type' => 'Product',
        'name' => 'Lifna Cloud',
        'offers' => ['@type' => 'Offer', 'price' => config('lifna.base_price_pence') / 100, 'priceCurrency' => 'GBP'],
    ]">
    <x-marketing.hero eyebrow="Pricing" title="One price per site. Pay for more only when you need it."
        lead="Every site gets live, test and preview environments, nightly security updates and verified backups." note="No card needed to start." />

    <x-marketing.section :n="1" id="plans" title="Plans">
        <x-marketing.tiers :items="$tiers" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="add-ons" title="Add-ons" alt>
        <x-marketing.table :cols="['Add-on', 'What you get', 'Price', 'Status']" :rows="$addons" :mono="[2]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
    <x-marketing.hub-footer :groups="app(\App\Services\MarketingPages::class)->groups()" />
</x-marketing.layout>
