@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $percent = fn(float $value): string => rtrim(rtrim(number_format($value, 2), '0'), '.') . '%';
    $showCover = $coverOffered || $totals['cover_pence'] > 0;
    $th = 'px-5 py-2 text-xs font-semibold text-fg-muted uppercase tracking-wider';
@endphp
<x-app-layout title="Revenue (Admin)">
    <x-page-header title="Revenue" :subtitle="'Dedicated server revenue per customer' .
        (app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? ', ex VAT' : '') .
        ($showCover ? '. Lifna fees and 24/7 cover are income' : '. Lifna fees are income') .
        '; server cost is passed on to the provider.'">
        <x-slot:actions>
            <x-button :href="route('admin.revenue', ['month' => $month->subMonth()->format('Y-m')])" variant="secondary" icon="lucide:chevron-left">
                {{ $month->subMonth()->format('M Y') }}</x-button>
            @if ($month->lt(now()->startOfMonth()))
                <x-button :href="route('admin.revenue', ['month' => $month->addMonth()->format('Y-m')])" variant="secondary" icon-right="lucide:chevron-right">
                    {{ $month->addMonth()->format('M Y') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.partials.tabs', ['group' => 'billing'])

    @if (!$coverOffered && $coveredServers->isNotEmpty())
        <x-alert tone="warning" class="mb-5" data-covered-servers>
            <p>24/7 cover is still on for these servers, though Lifna doesn't offer it. They aren't charged for it now, but tell their owners, and check
                earlier months for cover already invoiced:</p>
            <ul class="mt-2 list-disc pl-5">
                @foreach ($coveredServers as $server)
                    <li>{{ $server->name }}, {{ $server->user->email ?? 'no owner' }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif

    <div class="{{ $showCover ? 'sm:grid-cols-3' : 'sm:grid-cols-1' }} mb-5 grid gap-4" data-revenue-totals>
        @foreach ($showCover ? [['Lifna fees', $totals['management_fee_pence']], ['24/7 cover', $totals['cover_pence']], ['Lifna revenue', $totals['management_fee_pence'] + $totals['cover_pence']]] : [['Lifna fees', $totals['management_fee_pence']]] as [$label, $pence])
            <x-card>
                <p class="text-xs font-medium text-fg-muted">{{ $label }}, {{ $month->format('F Y') }}</p>
                <p class="mt-1 text-2xl font-semibold tracking-tight tabular-nums text-fg">{{ $money($pence) }}</p>
            </x-card>
        @endforeach
    </div>

    <x-card padding="p-0">
        @if ($rows === [])
            <div class="p-5">
                <x-empty-state icon="lucide:server" title="No dedicated servers billed in {{ $month->format('F Y') }}"
                    description="Customers show here once one of their servers is running." />
            </div>
        @else
            <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
                <table class="min-w-full divide-y divide-line">
                    <thead class="bg-subtle">
                        <tr>
                            <th class="{{ $th }} text-left">Customer</th>
                            <th class="{{ $th }} text-right">Servers</th>
                            <th class="{{ $th }} text-right">Lifna fees</th>
                            @if ($showCover)
                                <th class="{{ $th }} text-right">24/7 cover</th>
                            @endif
                            <th class="{{ $th }} text-right">Server cost</th>
                            <th class="{{ $th }} text-right">
                                {{ app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'Total ex VAT' : 'Total' }}</th>
                            <th class="{{ $th }} text-left">Terms</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($rows as $row)
                            <tr class="align-top" data-revenue-customer="{{ $row['user']->id }}">
                                <td class="px-5 py-3">
                                    <p class="text-sm font-semibold text-fg">{{ $row['user']->company_name ?: $row['user']->name }}</p>
                                    <p class="text-xs text-fg-muted">{{ $row['user']->email }} · {{ $row['status'] }}</p>
                                </td>
                                <td class="px-5 py-3 text-right text-sm tabular-nums text-fg-muted">{{ $row['servers'] }}</td>
                                <td class="px-5 py-3 text-right text-sm tabular-nums text-fg">
                                    {{ $money($row['management_fee_pence']) }}
                                    @if ($row['minimum_lines'] > 0)
                                        <p class="text-xs text-fg-muted">{{ $row['minimum_lines'] }} at the minimum</p>
                                    @endif
                                </td>
                                @if ($showCover)
                                    <td class="px-5 py-3 text-right text-sm tabular-nums text-fg">
                                        {{ $row['cover_pence'] > 0 ? $money($row['cover_pence']) : '—' }}</td>
                                @endif
                                <td class="px-5 py-3 text-right text-sm tabular-nums text-fg-muted">{{ $money($row['server_cost_pence']) }}</td>
                                <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-fg">{{ $money($row['subtotal_pence']) }}</td>
                                <td class="px-5 py-3 text-sm">
                                    <details>
                                        <summary class="cursor-pointer text-fg-muted">
                                            @if ($row['negotiated'])
                                                <x-badge tone="purple">Negotiated</x-badge>
                                            @else
                                                Standard
                                            @endif
                                            <span class="text-xs text-fg-muted">{{ $percent($row['terms']->managementPercent) }}, min
                                                {{ $money($row['terms']->managementMinimumPence) }}{{ $coverOffered ? ', cover +' . $percent($row['terms']->coverMarginPercent) : '' }}</span>
                                        </summary>
                                        <form method="POST" action="{{ route('admin.revenue.terms', $row['user']) }}" class="mt-3 w-64 space-y-2">
                                            @csrf
                                            @method('PUT')
                                            @foreach ([['management_fee_percent', 'Lifna fee %', $row['user']->management_fee_percent, $defaults->managementPercent], ['management_fee_minimum', 'Minimum fee £', $row['user']->management_fee_minimum_pence !== null ? $row['user']->management_fee_minimum_pence / 100 : null, $defaults->managementMinimumPence / 100], ...$coverOffered ? [['cover_margin_percent', '24/7 cover margin %', $row['user']->cover_margin_percent, $defaults->coverMarginPercent]] : []] as [$name, $label, $value, $placeholder])
                                                <div>
                                                    <x-label :for="$name . '-' . $row['user']->id">{{ $label }}</x-label>
                                                    <x-lifna::input id="{{ $name }}-{{ $row['user']->id }}" name="{{ $name }}" type="number"
                                                        step="0.01" min="0" value="{{ $value }}"
                                                        placeholder="{{ $placeholder }} (standard)" />
                                                </div>
                                            @endforeach
                                            <p class="text-xs text-fg-muted">Leave a box empty to use the standard rate.</p>
                                            <x-button type="submit" size="sm" variant="secondary">Save terms</x-button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-subtle">
                        <tr>
                            <td class="px-5 py-3 text-sm font-semibold text-fg">Total</td>
                            <td></td>
                            <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-fg">{{ $money($totals['management_fee_pence']) }}
                            </td>
                            @if ($showCover)
                                <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-fg">{{ $money($totals['cover_pence']) }}</td>
                            @endif
                            <td class="px-5 py-3 text-right text-sm tabular-nums text-fg-muted">{{ $money($totals['server_cost_pence']) }}</td>
                            <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-fg">{{ $money($totals['subtotal_pence']) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </x-card>
</x-app-layout>
