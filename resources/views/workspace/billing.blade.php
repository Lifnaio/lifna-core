@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $workspaceName = $team?->name ?? 'your personal space';
    $planPrice = config()->integer('lifna.base_price_pence');
    $hasCard = filled($user->pm_last_four);
    $invoiceTone = fn(string $status): string => match ($status) {
        'paid' => 'success',
        'open' => 'warning',
        'uncollectible' => 'danger',
        default => 'neutral',
    };
    $planLine = $billableSites . ' × ' . $money($planPrice);
    $planHint =
        'The earlier plan, billed monthly for each Live site. Estimated ' .
        $money($summary['total_pence']) .
        ' this month. It stays as it is until you choose to change it.';
    $billedToNote =
        'These are your own charges, ' .
        $user->name .
        '. Sites you create are billed to you, whichever team they are in' .
        ($team ? ', not to ' . $team->name . '.' : '.');
    $peopleCount = $team ? $team->members()->count() : 1;
    $serverCost = fn($server): string => match (true) {
        $server->provider === 'manual' => 'Billed by its provider, not by Lifna',
        ($serverPrices[$server->id] ?? null) === null => 'No price recorded',
        default => $money($serverPrices[$server->id]) . ' a month, billed through Lifna',
    };
    // The per-site plan only means something to accounts that still have a site on it.
    $onPerSitePlan = $billableSites > 0 || $subscribed;
@endphp
<x-app-layout title="Invoices and payment">
    @include('workspace._billing_header', ['current' => 'billing'])

    <div class="mt-6 space-y-8">
        <p class="text-sm text-fg-muted" data-billing-scope>{{ $billedToNote }}</p>

        <section aria-labelledby="plans-h" data-workspace-plans>
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="plans-h" class="text-sm font-semibold text-fg">Lifna subscription</h2>
                <span class="text-xs text-fg-muted">One monthly Lifna fee by how many servers you have. Servers are paid separately.</span>
            </div>
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-card border border-line bg-surface p-4 shadow-surface"
                @unless ($onPerSitePlan) data-billing-plan @endunless>
                <div>
                    <p class="font-medium text-fg">{{ $onPerSitePlan ? 'No workspace plan yet' : 'No Lifna plan charge' }}</p>
                    <p class="text-sm text-fg-muted">
                        {{ $planPricesConfirmed ? 'You are not paying for a workspace plan.' : 'Workspace plan prices are not confirmed yet, so you are not paying for one.' }}
                        Servers are billed separately.</p>
                </div>
            </div>
            <ul class="grid gap-4 md:grid-cols-3">
                @foreach ($plans as $plan)
                    @php
                        $recommended = $recommendedPlan !== null && $recommendedPlan->key === $plan->key;
                    @endphp
                    <li class="flex flex-col rounded-card border border-line bg-surface p-4 shadow-surface" data-workspace-plan="{{ $plan->key }}">
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="font-medium text-fg">{{ $plan->label }}</h3>
                            @if ($recommended)
                                <x-lifna::badge tone="info">Fits your {{ $managedServers }} {{ str('server')->plural($managedServers) }}</x-lifna::badge>
                            @endif
                        </div>
                        <p class="mt-1 text-sm text-fg-muted">{{ $plan->serversLabel() }}, with as many websites and environments as
                            they can run.</p>
                        <p class="mt-3 font-mono text-sm text-fg">{{ $plan->priceLabel() }}</p>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-xs text-fg-muted">
                {{ $onPerSitePlan ? 'Nothing changes on your current subscription until you choose a new plan.' : 'You can’t buy one of these here yet.' }}
                Visitors, bandwidth and storage are not sold as extras on these plans.</p>
        </section>

        <section aria-labelledby="people-h" data-billing-people>
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="people-h" class="text-sm font-semibold text-fg">People</h2>
                <span class="text-xs text-fg-muted">Nobody is charged for by the seat.</span>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-card border border-line bg-surface p-4 shadow-surface">
                <p class="text-sm text-fg-muted"><span class="text-fg">{{ $peopleCount . ' ' . str('person')->plural($peopleCount) }}</span> in
                    {{ $workspaceName }}. Inviting more does not change what you pay.</p>
                @if ($team)
                    <x-lifna::button variant="secondary" size="sm" :href="route('workspace.members')">Members</x-lifna::button>
                @endif
            </div>
        </section>

        <section aria-labelledby="infra-h" data-billing-infrastructure>
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="infra-h" class="text-sm font-semibold text-fg">Infrastructure</h2>
                <span class="text-xs text-fg-muted">Your servers, separate from the Lifna fee.</span>
            </div>
            @if ($servers->isEmpty())
                <p class="rounded-card border border-line bg-surface p-4 text-sm text-fg-muted">No servers yet.</p>
            @else
                <ul class="divide-y divide-line rounded-card border border-line bg-surface text-sm shadow-surface">
                    @foreach ($servers as $server)
                        <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-3">
                            <a href="{{ route('servers.show', $server) }}"
                                class="font-mono text-xs font-medium text-fg hover:underline">{{ $server->name }}</a>
                            <span class="text-fg-muted">{{ $serverCost($server) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @include('workspace._spend_table', [
            'title' => 'Sites billed to you',
            'headingId' => 'billed-h',
            'totalLabel' => 'Estimated site charges this month',
            'subtitle' => 'Every site you created, across your personal space and teams.',
        ])

        <section aria-labelledby="pay-h">
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="pay-h" class="text-sm font-semibold text-fg">Payment</h2>
                <span class="text-xs text-fg-muted">Used for everything Lifna bills you for.</span>
            </div>
            <div class="divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                <div class="flex flex-wrap items-center justify-between gap-3 p-4" data-billing-payment-method>
                    <div class="flex min-w-0 items-start gap-3">
                        <iconify-icon icon="lucide:credit-card" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                        <div>
                            @if ($hasCard)
                                <p class="font-medium text-fg">{{ ucfirst($user->pm_type ?? 'Card') }} ending {{ $user->pm_last_four }}</p>
                                <p class="text-sm text-fg-muted">What Lifna bills you is charged to this card.</p>
                            @else
                                <p class="font-medium text-fg">No card on file</p>
                                <p class="text-sm text-fg-muted">Add one before Lifna bills you for a server or a plan.</p>
                            @endif
                        </div>
                    </div>
                    @if ($portalAvailable)
                        <form method="POST" action="{{ route('workspace.billing.portal') }}">
                            <x-lifna::button :variant="$hasCard ? 'secondary' : 'primary'" size="sm">{{ $hasCard ? 'Manage payment method' : 'Add payment method' }}</x-lifna::button>
                            @csrf
                        </form>
                    @else
                        <span class="text-sm text-fg-muted">Card payments are not set up on this Lifna install.</span>
                    @endif
                </div>

                @if ($portalAvailable)
                    <div class="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div class="flex min-w-0 items-start gap-3">
                            <iconify-icon icon="lucide:receipt" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                            <div>
                                <p class="font-medium text-fg">Billing details</p>
                                <p class="text-sm text-fg-muted">Company name, address and tax details on your invoices.</p>
                            </div>
                        </div>
                        <form method="POST" action="{{ route('workspace.billing.portal') }}">
                            <x-lifna::button variant="secondary" size="sm">Edit in Stripe</x-lifna::button>
                            @csrf
                        </form>
                    </div>
                @endif
            </div>
        </section>

        <section aria-labelledby="invoices-h" data-billing-invoices>
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="invoices-h" class="text-sm font-semibold text-fg">Invoices</h2>
                <span class="text-xs text-fg-muted">Your last 12 invoices from Stripe.</span>
            </div>
            @if ($invoices === null)
                <x-lifna::alert tone="warning">We could not load your invoices from Stripe just now. Refresh the page to try again.</x-lifna::alert>
            @elseif (count($invoices) === 0)
                <div class="rounded-card border border-line bg-surface">
                    <x-lifna::empty-state icon="lucide:receipt" title="No invoices yet"
                        description="Your first invoice arrives after Lifna first bills you for a server or a plan." />
                </div>
            @else
                <x-lifna::table caption="Invoices">
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Invoice</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Date</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                            <th scope="col" class="px-4 py-2.5 text-right font-medium">Amount</th>
                            <th scope="col" class="px-4 py-2.5"><span class="sr-only">Open</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($invoices as $invoice)
                            @php
                                $amount =
                                    $invoice['currency'] === 'GBP'
                                        ? $money($invoice['total_pence'])
                                        : number_format($invoice['total_pence'] / 100, 2) . ' ' . $invoice['currency'];
                            @endphp
                            <tr class="max-sm:relative">
                                <td data-primary class="px-4 py-3 font-mono text-xs max-sm:!pr-16">{{ $invoice['number'] }}</td>
                                <td data-label="Date" class="px-4 py-3 text-fg-muted">{{ $invoice['date']->format('j M Y') }}</td>
                                <td data-label="Status" class="px-4 py-3"><x-lifna::badge :tone="$invoiceTone($invoice['status'])">{{ ucfirst($invoice['status']) }}</x-lifna::badge>
                                </td>
                                <td data-label="Amount" class="px-4 py-3 font-mono text-xs sm:text-right">{{ $amount }}</td>
                                <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                                    @if ($invoice['url'])
                                        <x-lifna::link :href="$invoice['url']" :external="true">Open<span class="sr-only"> invoice
                                                {{ $invoice['number'] }}</span></x-lifna::link>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            @endif
        </section>

        @if ($onPerSitePlan)
            <section aria-labelledby="legacy-h" data-billing-legacy>
                <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="legacy-h" class="text-sm font-semibold text-fg">Earlier per-site plan</h2>
                    <span class="text-xs text-fg-muted">Only for sites that were on it before workspace plans.</span>
                </div>
                <div class="rounded-card border border-line bg-surface shadow-surface">
                    <div class="flex flex-wrap items-center justify-between gap-3 p-4" data-billing-plan>
                        <div class="flex min-w-0 items-start gap-3">
                            <iconify-icon icon="lucide:layers" class="mt-0.5 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                            <div>
                                <p class="font-medium text-fg">Current plan: Live, per site <span
                                        class="ml-1 font-mono text-xs font-normal">{{ $planLine }}</span></p>
                                <p class="text-sm text-fg-muted">{{ $planHint }}</p>
                                @if ($summary['discount_pence'] > 0)
                                    <p class="text-sm text-fg-muted">− {{ $money($summary['discount_pence']) }} discount</p>
                                @endif
                            </div>
                        </div>
                        @if ($subscribed)
                            <x-lifna::badge tone="success">Subscribed</x-lifna::badge>
                        @elseif ($billableSites > 0)
                            <x-lifna::badge tone="warning">Not subscribed yet</x-lifna::badge>
                        @endif
                    </div>

                </div>
            </section>
        @endif

        @if ($deals->isNotEmpty())
            <div data-billing-deals>
                <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="deals-h" class="text-sm font-semibold text-fg">Your deals</h2>
                    <span class="text-xs text-fg-muted">Free plans and discounts Lifna has given you. Stripe shows the discount on each invoice.</span>
                </div>
                <x-lifna::table caption="Your deals">
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Deal</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Applies to</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Ends</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($deals as $row)
                            @php
                                $deal = $row['deal'];
                                $target = match (true) {
                                    $deal->targetType() === 'customer' => 'On every site you own',
                                    $deal->targetType() === 'team' => 'On sites in ' . $deal->targetName(),
                                    $deal->exists => 'On ' . $deal->targetName(),
                                    default => 'Agency volume discount',
                                };
                                $siteCount = $row['sites']->count() . ' ' . str('site')->plural($row['sites']->count());
                            @endphp
                            <tr data-billing-deal>
                                <td data-primary class="px-4 py-3 font-medium text-fg">{{ $deal->label() }}</td>
                                <td data-label="Applies to" class="px-4 py-3 text-fg-muted">{{ $target . ' · ' . $siteCount }}</td>
                                <td data-label="Ends" class="px-4 py-3">
                                    <x-lifna::badge
                                        :tone="$deal->ends_at ? 'warning' : 'neutral'">{{ $deal->ends_at ? 'Ends ' . $deal->ends_at->format('j M Y') : 'No end date' }}</x-lifna::badge>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            </div>
        @endif

    </div>
</x-app-layout>
