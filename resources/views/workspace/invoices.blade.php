@php
    use App\Services\Billing\Money;
    $tones = ['paid' => 'success', 'open' => 'warning', 'uncollectible' => 'danger'];
    $card = $workspace->pm_last_four;
@endphp
<x-app-layout title="Invoices and payment">
    @include('workspace._plan_tabs', ['current' => 'invoices', 'workspaceName' => $workspace->name()])
    <div class="mt-6 space-y-6">
        @if (!$canManage)
            <p class="rounded-card border border-line bg-surface p-4 text-sm text-fg-muted shadow-surface">Owners and admins of {{ $workspace->name() }} can see
                invoices and payment details.</p>
        @else
            <section class="flex flex-wrap items-center justify-between gap-4 rounded-card border border-line bg-surface p-4 shadow-surface sm:p-5"
                aria-labelledby="card-h">
                <div>
                    <h2 id="card-h" class="text-sm font-semibold text-fg">
                        {{ $card ? ucfirst($workspace->pm_type ?? 'Card') . ' ending ' . $card : 'No card yet' }}</h2>
                    <p class="text-sm text-fg-muted">
                        {{ $workspace->stripe_id ? 'Your card, company name, address and tax number are kept by Stripe.' : 'You add a card and billing details when you choose a plan.' }}
                    </p>
                </div>
                @if ($workspace->stripe_id)
                    <form method="POST" action="{{ route('workspace.subscription.portal') }}"><x-lifna::button variant="secondary">Change payment and billing
                            details</x-lifna::button>@csrf</form>
                @else
                    <x-lifna::button variant="secondary" :href="route('workspace.subscription')">Choose a plan</x-lifna::button>
                @endif
            </section>
            <section aria-labelledby="invoices-h">
                <h2 id="invoices-h" class="mb-3 text-sm font-semibold text-fg">Invoices</h2>
                @if ($invoices === null)
                    <x-lifna::alert tone="warning">We could not load your invoices from Stripe just now. Refresh the page to try again.</x-lifna::alert>
                @elseif ($invoices === [])
                    <div class="rounded-card border border-line bg-surface"><x-lifna::empty-state icon="lucide:receipt" title="No invoices yet"
                            description="Your first one arrives when you start a plan." /></div>
                @else
                    <x-lifna::table caption="Invoices">
                        <thead class="border-b border-line text-left text-xs text-fg-muted">
                            <tr>
                                <th scope="col" class="px-4 py-2.5 font-medium">Invoice</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">For</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Date</th>
                                <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                                <th scope="col" class="px-4 py-2.5 text-right font-medium">
                                    {{ app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'Total with VAT' : 'Total' }}</th>
                                <th scope="col" class="px-4 py-2.5"><span class="sr-only">Open</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($invoices as $invoice)
                                <tr>
                                    <td data-primary class="px-4 py-3 font-mono text-xs">{{ $invoice->number }}</td>
                                    <td data-label="For" class="px-4 py-3">{{ $invoice->description }}</td>
                                    <td data-label="Date" class="px-4 py-3 text-fg-muted">{{ $invoice->date->format('j M Y') }}</td>
                                    <td data-label="Status" class="px-4 py-3"><x-lifna::badge
                                            :tone="$tones[$invoice->status] ?? 'neutral'">{{ $invoice->status === 'open' ? 'Unpaid' : ucfirst($invoice->status) }}</x-lifna::badge></td>
                                    <td data-label="{{ app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'Total with VAT' : 'Total' }}"
                                        class="px-4 py-3 font-mono text-xs sm:text-right">
                                        {{ $invoice->currency === 'GBP' ? Money::full($invoice->totalPence) : number_format($invoice->totalPence / 100, 2) . ' ' . $invoice->currency }}
                                    </td>
                                    <td class="px-4 py-3 sm:text-right">
                                        @if ($invoice->url)
                                            <x-lifna::link :href="$invoice->url" :external="true">Open<span class="sr-only"> invoice
                                                    {{ $invoice->number }}</span></x-lifna::link>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-lifna::table>
                @endif
            </section>
            @if ($personalInvoices)
                <section aria-labelledby="personal-h">
                    <h2 id="personal-h" class="text-sm font-semibold text-fg">Billed to you before this plan</h2>
                    <p class="mb-3 mt-1 text-sm text-fg-muted">On your own card. Only you see these.</p>
                    <ul class="divide-y divide-line rounded-card border border-line bg-surface text-sm shadow-surface">
                        @foreach ($personalInvoices as $invoice)
                            <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                <span><span class="font-mono text-xs">{{ $invoice['number'] }}</span> <span
                                        class="text-fg-muted">{{ $invoice['date']->format('j M Y') }},
                                        {{ $invoice['status'] === 'open' ? 'unpaid' : $invoice['status'] }}</span></span>
                                <span class="flex items-center gap-4"><span
                                        class="font-mono text-xs">{{ number_format($invoice['total_pence'] / 100, 2) . ' ' . $invoice['currency'] }}</span>
                                    @if ($invoice['url'])
                                        <x-lifna::link :href="$invoice['url']" :external="true">Open<span class="sr-only"> invoice
                                                {{ $invoice['number'] }}</span></x-lifna::link>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        @endif
    </div>
</x-app-layout>
