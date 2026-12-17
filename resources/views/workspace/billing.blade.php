@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $planPrice = config()->integer('lifna.base_price_pence');
    $hasCard = filled($user->pm_last_four);
    $invoiceTone = fn(string $status): string => match ($status) {
        'paid' => 'success',
        'open' => 'warning',
        'uncollectible' => 'danger',
        default => 'neutral',
    };
@endphp
<x-app-layout title="Billing">
    <x-page-header title="Billing" icon="lucide:credit-card"
        subtitle="Your plan, payment method and invoices. Sites you create are billed to you, whichever team they are in." />

    <div class="space-y-5">
        @if (session('error'))
            <x-alert tone="danger">{{ session('error') }}</x-alert>
        @endif

        <div class="grid gap-5 lg:grid-cols-2">
            <x-card title="Plan" subtitle="Live plan, billed monthly per live site." data-billing-plan>
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <p class="text-3xl font-bold tabular-nums text-slate-900">{{ $money($summary['total_pence']) }}</p>
                        <p class="mt-1 text-sm text-slate-500">estimated this month</p>
                    </div>
                    @if ($subscribed)
                        <x-badge tone="success" icon="lucide:check">Subscribed</x-badge>
                    @elseif ($billableSites > 0)
                        <x-badge tone="warning" icon="lucide:alert-triangle">Not subscribed yet</x-badge>
                    @else
                        <x-badge tone="neutral">No live sites</x-badge>
                    @endif
                </div>
                <dl class="mt-5 grid grid-cols-2 gap-3 text-sm">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Live sites</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ $billableSites }} × {{ $money($planPrice) }}</dd>
                        @if ($summary['discount_pence'] > 0)
                            <dd class="mt-0.5 text-xs font-medium text-purple-700">− {{ $money($summary['discount_pence']) }} discount</dd>
                        @endif
                    </div>
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
                        <dt class="text-xs font-medium text-slate-500">Add-ons and overage</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ $money($summary['addons_pence'] + $summary['overage_pence']) }}</dd>
                    </div>
                </dl>
                <a href="{{ route('workspace.usage') }}" class="mt-4 inline-flex items-center gap-1 text-sm font-medium text-purple-700 hover:text-purple-900">
                    See usage and spend by site <iconify-icon icon="lucide:arrow-right"></iconify-icon>
                </a>
            </x-card>

            <x-card title="Payment method" subtitle="The card your Live plan and add-ons are charged to." data-billing-payment-method>
                <div class="flex items-center gap-4">
                    <div
                        class="flex h-12 w-16 flex-shrink-0 items-center justify-center rounded-lg {{ $hasCard ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-400' }}">
                        <iconify-icon icon="lucide:credit-card" class="text-2xl"></iconify-icon>
                    </div>
                    <div class="min-w-0">
                        @if ($hasCard)
                            <p class="font-semibold text-slate-900">{{ ucfirst($user->pm_type ?? 'Card') }} ending {{ $user->pm_last_four }}</p>
                            <p class="text-sm text-slate-500">Used for every site you own.</p>
                        @else
                            <p class="font-semibold text-slate-900">No card on file</p>
                            <p class="text-sm text-slate-500">Add one to take a site live or connect a custom domain.</p>
                        @endif
                    </div>
                </div>
                @if ($portalAvailable)
                    <form method="POST" action="{{ route('workspace.billing.portal') }}" class="mt-5">
                        @csrf
                        <x-button :variant="$hasCard ? 'secondary' : 'primary'" icon="lucide:external-link">
                            {{ $hasCard ? 'Manage payment method' : 'Add payment method' }}
                        </x-button>
                    </form>
                    <p class="mt-2 text-xs text-slate-500">Opens Stripe's secure billing page. You come back here when you're done.</p>
                @else
                    <p class="mt-5 text-sm text-slate-500">Card payments are not set up on this Lifna install.</p>
                @endif
            </x-card>
        </div>

        @if ($deals->isNotEmpty())
            <x-card title="Your deals" subtitle="Free plans and discounts Lifna has given you. Stripe shows the discount on each invoice." padding="p-0"
                data-billing-deals>
                <ul class="divide-y divide-slate-100">
                    @foreach ($deals as $row)
                        @php($deal = $row['deal'])
                        <li class="flex flex-wrap items-center gap-4 px-5 py-4 text-sm" data-billing-deal>
                            <div
                                class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg {{ $deal->isFree() ? 'bg-emerald-50 text-emerald-700' : 'bg-purple-50 text-purple-700' }}">
                                <iconify-icon icon="{{ $deal->isFree() ? 'lucide:gift' : 'lucide:badge-percent' }}" class="text-xl"></iconify-icon>
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="font-semibold text-slate-900">{{ $deal->label() }}</p>
                                <p class="text-xs text-slate-500">
                                    @if ($deal->targetType() === 'customer')
                                        On every site you own
                                    @elseif ($deal->targetType() === 'team')
                                        On sites in {{ $deal->targetName() }}
                                    @elseif ($deal->exists)
                                        On {{ $deal->targetName() }}
                                    @else
                                        Agency volume discount
                                    @endif
                                    · {{ $row['sites']->count() }} {{ \Illuminate\Support\Str::plural('site', $row['sites']->count()) }}
                                </p>
                            </div>
                            <x-badge :tone="$deal->ends_at ? 'warning' : 'neutral'" icon="lucide:calendar">
                                {{ $deal->ends_at ? 'Ends ' . $deal->ends_at->format('j M Y') : 'No end date' }}
                            </x-badge>
                        </li>
                    @endforeach
                </ul>
            </x-card>
        @endif

        <x-card title="Invoices" subtitle="Your last 12 invoices from Stripe." padding="p-0" data-billing-invoices>
            @if ($invoices === null)
                <div class="p-5">
                    <x-alert tone="warning">We could not load your invoices from Stripe just now. Refresh the page to try again.</x-alert>
                </div>
            @elseif (count($invoices) === 0)
                <x-empty-state icon="lucide:receipt" title="No invoices yet" description="Your first invoice arrives when a site goes live on the Live plan." />
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($invoices as $invoice)
                        <li class="flex items-center gap-4 px-5 py-3 text-sm">
                            <iconify-icon icon="lucide:receipt" class="flex-shrink-0 text-lg text-slate-400"></iconify-icon>
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-slate-900">{{ $invoice['number'] }}</p>
                                <p class="text-xs text-slate-500">{{ $invoice['date']->format('j M Y') }}</p>
                            </div>
                            <x-badge :tone="$invoiceTone($invoice['status'])">{{ ucfirst($invoice['status']) }}</x-badge>
                            <span class="w-24 text-right font-semibold tabular-nums text-slate-900">
                                {{ $invoice['currency'] === 'GBP' ? $money($invoice['total_pence']) : number_format($invoice['total_pence'] / 100, 2) . ' ' . $invoice['currency'] }}
                            </span>
                            @if ($invoice['url'])
                                <a href="{{ $invoice['url'] }}" target="_blank" rel="noopener" class="text-purple-700 hover:text-purple-900"
                                    aria-label="Open invoice {{ $invoice['number'] }}"><iconify-icon icon="lucide:external-link"></iconify-icon></a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        @include('workspace._spend_table', [
            'title' => 'Sites billed to you',
            'subtitle' => 'Every site you created, across your personal space and teams.',
        ])
    </div>
</x-app-layout>
