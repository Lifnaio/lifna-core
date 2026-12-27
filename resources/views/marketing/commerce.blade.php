@php
    $kickstart = config('lifna.site_starters')['centarro/commerce-kickstart-project'];

    $different = [
        [
            'title' => 'Most shop pages can’t be cached',
            'text' =>
                'A cart, a checkout and a signed-in customer each need their own page from PHP and the database. Size the server for people buying, not only for people reading.',
        ],
        [
            'title' => 'Orders arrive while you deploy',
            'text' => 'Lifna backs production up before each deploy, and production waits until you press Deploy, so you can choose a quiet hour.',
        ],
        ['title' => 'Queues matter', 'text' => 'Order emails, stock updates and exports often run from a queue. Add a worker so they don’t wait for cron.'],
        [
            'title' => 'Restoring is not a simple undo',
            'text' => 'Going back to last night’s backup also removes the orders taken since. For most problems, fix forward with a new deploy.',
        ],
    ];

    $test = [
        ['cells' => ['Payment keys', 'Give previews the gateway’s test keys. They inherit production’s variables until you override them']],
        [
            'cells' => [
                'Customer data',
                'Names and email addresses are scrubbed in the usual Drupal places. Add rules of your own for order fields your shop has added',
            ],
        ],
        ['cells' => ['A full order', 'Buy something, refund it and read both emails, before each release that touches checkout']],
        ['cells' => ['Tax and delivery', 'Try an address in every zone you sell to, including one you don’t']],
    ];

    $faq = [
        [
            'Is Commerce Kickstart required?',
            "No. It is a quick start with a theme, catalogue, cart and checkout, installed from the {$kickstart['version']} range. You can also import any Composer-based Drupal Commerce site.",
        ],
        [
            'Which payment providers work?',
            'Any with a Drupal Commerce module. The module and your account with the provider do the work. Lifna doesn’t handle card details or take a share.',
        ],
        [
            'Does Lifna make my shop PCI compliant?',
            'No. That depends on how your shop takes cards and is between you and your payment provider. Using the provider’s own payment page keeps card details off your server.',
        ],
        ['Should a shop share a server?', 'A small one can. Give a busy shop its own server, so a rush on another site can’t slow the checkout.'],
    ];
@endphp
<x-marketing.page current="marketing.commerce" crumb="Drupal Commerce hosting" checked="2026-12-23" title="Drupal Commerce Hosting on Your Own Server | Lifna Cloud"
    description="Run a Drupal Commerce shop on a server of your own. What makes a shop harder to host, how to test checkout on a preview, and who handles payments.">
    <x-marketing.hero eyebrow="Drupal Commerce hosting" title="A Drupal shop on a server you choose."
        lead="Start with Commerce Kickstart or bring a shop you have built. Try each change on a copy, with test payments, before a customer sees it.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create a shop</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('migrate')">Move an existing shop</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-23" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="different" title="What is different about hosting a shop">
        <x-marketing.features :columns="2" :items="$different" />
        <x-marketing.cost-link />
    </x-marketing.section>

    <x-marketing.section :n="2" id="test" title="What to check on a preview" alt
        intro="A preview is a working copy of the shop with its own address, so you can place an order without touching the real one.">
        <x-marketing.table :cols="['Check', 'What to do']" :rows="$test" />
        <x-marketing.prose :paragraphs="[]" :link="['How preview environments work', route('marketing.previews')]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
