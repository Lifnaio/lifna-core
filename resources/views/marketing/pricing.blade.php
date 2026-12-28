@php
    $offer = app(\App\Services\MarketingOffer::class);
    $catalogue = app(\App\Services\Billing\PlanCatalogue::class);
    $confirmed = $catalogue->pricesConfirmed();
    $trialDays = $catalogue->publicFeed()['trial_days'];
    $largest = $catalogue->largest()?->servers ?? 0;
    $previewEnvs = config('lifna.max_preview_environments');
    $cta = $trialDays > 0 ? "Start a {$trialDays}-day trial" : 'Create an account';
    $noUnits = 'No charge per website, team member or visit';

    $launchMonths = $confirmed ? $catalogue->launchMonths() : 0;
    $launchAfter = $trialDays > 0 && $catalogue->trialNeedsCard() ? ' after the trial' : '';
    $yearlySaving = $catalogue->yearlySaving();
    $tiers = array_map(
        fn(\App\Services\Billing\Plan $plan): array => [
            'key' => $plan->key,
            'name' => $plan->label,
            'text' => $plan->description,
            'price' =>
                ($plan->pricePublished && $plan->launchPence ? \App\Services\Billing\Money::short($plan->launchPence) : $plan->price()) ??
                \App\Services\Billing\Plan::PRICE_PENDING,
            'priced' => $plan->pricePublished,
            'then' => $plan->pricePublished && $plan->launchPence ? "for your first {$launchMonths} months{$launchAfter}, then {$plan->price()} a month" : null,
            'yearly' => $plan->soldYearly()
                ? 'Or ' . \App\Services\Billing\Money::short($plan->yearlyPence) . ' a year' . ($yearlySaving ? ": {$yearlySaving}" : '')
                : null,
            'servers' => $plan->serversLabel(),
            'featured' => $plan->key === 'professional',
            'cta' => $confirmed ? [$cta, route('register', ['plan' => $plan->key])] : ['Register interest', route('interest.create')],
            'list' => ['As many websites and environments as they can run', 'Your whole team'],
        ],
        $catalogue->onSale(),
    );

    $included = [
        ['title' => 'Git deploys', 'text' => 'Deploy from GitHub, with a log of every step. Production waits for you by default.'],
        [
            'title' => 'Test and preview environments',
            'text' => "Up to {$previewEnvs} for each site. They use your server’s capacity and never add to the price.",
        ],
        ['title' => 'Domains and SSL', 'text' => 'Add your own domains. Certificates are issued and renewed for you.'],
        ['title' => 'Security checks', 'text' => 'A check every night, and a tested pull request when an update is needed.'],
        [
            'title' => 'Backups',
            'text' => 'Every night and before production deploys, encrypted, with restore from the dashboard. Storage outside Lifna is extra.',
        ],
        ['title' => 'Your team', 'text' => 'Invite colleagues as admins, developers or viewers. Everyone shares the workspace’s one subscription.'],
    ];

    $bills = [
        ['cells' => ['Lifna subscription', 'Lifna', 'The software that builds, deploys, backs up and monitors your sites', 'Number of servers']],
        [
            'logos' => ['hetzner'],
            'cells' => ['Servers', 'Lifna, on a monthly invoice of its own', 'The machines your sites run on', 'Region, size and traffic'],
        ],
        ['cells' => ['Everything else', 'Whoever you choose', 'Domains, a CDN, email in volume, extra backup storage, paid modules', 'What you use']],
    ];

    $faq = [
        ...$confirmed ? [] : [['When will prices be published?', 'When they are final. Register interest if you would like to hear about it.']],
        [
            'Is pricing per website?',
            'No. You pay for the workspace, by how many servers it has. Adding a website to a server you already have costs nothing more.',
        ],
        [
            'Can several websites share one server?',
            'Yes. How many depends on their traffic, their size and the server. Lifna shows each server’s memory, CPU and disk so you can see when it is getting full.',
        ],
        [
            'Is Lifna Cloud a hosting provider?',
            'Not in the usual sense. Your sites run on servers at Hetzner that Lifna creates for you alone. Lifna sets those servers up for Drupal, then deploys, backs up and monitors the sites on them.',
        ],
        [
            'Can I bring my own server?',
            'Not on Lifna Cloud. Lifna creates every server, so each one is set up and backed up the same way. To use your own machines, you can run Lifna Core yourself.',
        ],
        ['Where are the servers?', 'At Hetzner Cloud. You choose the region when you order, and the server runs only your sites.'],
        ['Is there a limit on visits?', 'No. Your server’s capacity is the limit. Hetzner charges for traffic above its own allowance.'],
        [
            'What happens when I need more servers?',
            $largest > 0 ? "Move up a plan at any time. The largest covers {$largest} servers; if you need more, talk to us." : 'Move up a plan at any time.',
        ],
        [
            'What happens when a server is full?',
            'Lifna warns you as memory or disk runs low. You can move to a bigger server, remove environments you have finished with, or put a busy site on a server of its own.',
        ],
        [
            'What happens to my websites if I cancel?',
            'They keep running. They are on servers that run only your sites, and Lifna never deletes a website, a backup or your server because a subscription ended.',
        ],
        [
            'Can I move an existing Drupal site, or start a new one?',
            'Both. Import a Composer-based site from GitHub and send its database and files with DDEV, or start from Drupal CMS, Commerce Kickstart or plain Drupal.',
        ],
        ...$trialDays > 0
            ? [
                [
                    'What does the free trial cover?',
                    "The Lifna plan, for {$trialDays} days. Servers are never part of it: a server is charged from the day it is created." .
                    ($catalogue->trialNeedsCard()
                        ? ' You add a card to start, and the plan is charged to it when the trial ends unless you cancel first.'
                        : ''),
                ],
            ]
            : [],
        ...$launchMonths > 0
            ? [
                [
                    'How long does the launch price last?',
                    "Your first {$launchMonths} monthly payments for the Lifna plan{$launchAfter}. After that you pay the full price shown beside it, and we email you a week before it changes. It is for customers who haven’t had a paid plan before. If your account has a discount of its own, you get that instead.",
                ],
            ]
            : [],
        ...$catalogue->soldYearly()
            ? [
                [
                    'Can I pay yearly?',
                    'Yes. Pay for the Lifna plan once a year' .
                    ($yearlySaving ? " and get {$yearlySaving}" : '') .
                    '. Servers are still charged monthly, because their price follows Hetzner’s. You can move up a plan during the year and pay the difference. If you cancel, the plan runs to the end of the year you have paid for.' .
                    ($launchMonths > 0 ? ' The launch price is for monthly payments only.' : ''),
                ],
            ]
            : [],
        ['Are backups included?', 'Taking, checking and restoring them is. Long-term or extra storage with another company is billed by that company.'],
        [
            'Can I run Lifna myself instead?',
            'Yes. Lifna Core is open source under Apache 2.0. Running it yourself means looking after Lifna as well as your sites, and there is no simple installer yet.',
        ],
        [
            'Is Lifna Pilot included?',
            'Pilot is a separate product for AI-assisted development and maintenance. It works with Cloud, and Cloud works without it.',
        ],
        ['I already pay Lifna for a site. What changes?', 'Nothing, until you choose to move. Your current price and subscription stay as they are.'],
    ];

    $title = 'Lifna Cloud Pricing: One Subscription, Not One per Site';
    $description =
        'Low-cost Drupal hosting on your own servers. One Lifna subscription for the workspace, by number of servers, with no charge per website or visit.';
    // An offer without a price is invalid, so search engines get none until the prices are final.
    $offers = $offer->structuredOffers();
@endphp
<x-marketing.page current="pricing" crumb="Pricing" :title="$title" :description="$description" :schema="$offers ? ['@type' => 'Product', 'name' => 'Lifna Cloud', 'description' => $description, 'offers' => $offers] : null">
    <x-marketing.hero eyebrow="Pricing" title="Your servers. Your websites. One simple subscription."
        lead="Pay by the number of servers, not for each website on them. The servers themselves are separate, at a price you choose and can see."
        :note="$confirmed ? null : 'We are finalising the prices. The plans below show how they will work.'" />

    <x-marketing.section id="plans" title="Plans">
        <x-marketing.tiers :items="$tiers" />
        <p class="mt-6 max-w-3xl text-sm leading-relaxed text-fg-muted">Prices are for one personal or team workspace. {{ $noUnits }}. Servers and outside
            services are paid for separately.
            {{ $launchMonths > 0 ? 'The launch price is for new customers and covers the Lifna plan, not servers.' : '' }}
            {{ $confirmed ? $catalogue->taxNote() : '' }}</p>
    </x-marketing.section>

    @if ($confirmed)
        <x-marketing.section id="calculator" title="What will your hosting cost?" intro="Your infrastructure. One Lifna subscription. No per-site fees." alt>
            <x-marketing.calculator />
            <x-marketing.cost-examples />
        </x-marketing.section>
    @endif

    <x-marketing.section id="included" title="In every plan">
        <x-marketing.features :items="$included" />
    </x-marketing.section>

    <x-marketing.section id="bills" title="Who bills you for what" alt>
        <x-marketing.table :cols="['Cost', 'Who you pay', 'What it covers', 'What changes it']" :rows="$bills" />
        <x-marketing.prose :paragraphs="['Hetzner lists its prices in euros, so an estimate in pounds moves with the exchange rate.']" :link="['What makes Drupal hosting cheap or expensive', route('marketing.affordable')]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
