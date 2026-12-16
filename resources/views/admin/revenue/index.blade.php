@php
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $percent = fn(float $value): string => rtrim(rtrim(number_format($value, 2), '0'), '.') . '%';
    $th = 'px-5 py-2 text-xs font-semibold text-slate-500 uppercase tracking-wider';
@endphp
<x-app-layout title="Revenue (Admin)">
    <x-page-header title="Revenue"
        subtitle="Dedicated server revenue per customer, ex VAT. Management fees and 24/7 cover are Lifna's; server cost is passed on to the provider."
        icon="lucide:pound-sterling">
        <x-slot:actions>
            <x-button :href="route('admin.revenue', ['month' => $month->subMonth()->format('Y-m')])" variant="secondary" icon="lucide:chevron-left">
                {{ $month->subMonth()->format('M Y') }}</x-button>
            @if ($month->lt(now()->startOfMonth()))
                <x-button :href="route('admin.revenue', ['month' => $month->addMonth()->format('Y-m')])" variant="secondary" icon-right="lucide:chevron-right">
                    {{ $month->addMonth()->format('M Y') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="mb-5 grid gap-4 sm:grid-cols-3" data-revenue-totals>
        @foreach ([['Management fees', $totals['management_fee_pence']], ['24/7 cover', $totals['cover_pence']], ['Lifna revenue', $totals['management_fee_pence'] + $totals['cover_pence']]] as [$label, $pence])
            <x-card>
                <p class="text-xs font-medium text-slate-500">{{ $label }}, {{ $month->format('F Y') }}</p>
                <p class="mt-1 text-2xl font-semibold tracking-tight tabular-nums text-slate-900">{{ $money($pence) }}</p>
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
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-100">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="{{ $th }} text-left">Customer</th>
                            <th class="{{ $th }} text-right">Servers</th>
                            <th class="{{ $th }} text-right">Management fees</th>
                            <th class="{{ $th }} text-right">24/7 cover</th>
                            <th class="{{ $th }} text-right">Server cost</th>
                            <th class="{{ $th }} text-right">Total ex VAT</th>
                            <th class="{{ $th }} text-left">Terms</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($rows as $row)
                            <tr class="align-top" data-revenue-customer="{{ $row['user']->id }}">
                                <td class="px-5 py-3">
                                    <p class="text-sm font-semibold text-slate-900">{{ $row['user']->company_name ?: $row['user']->name }}</p>
                                    <p class="text-xs text-slate-500">{{ $row['user']->email }} · {{ $row['status'] }}</p>
                                </td>
                                <td class="px-5 py-3 text-right text-sm tabular-nums text-slate-700">{{ $row['servers'] }}</td>
                                <td class="px-5 py-3 text-right text-sm tabular-nums text-slate-900">
                                    {{ $money($row['management_fee_pence']) }}
                                    @if ($row['minimum_lines'] > 0)
                                        <p class="text-xs text-slate-500">{{ $row['minimum_lines'] }} at the minimum</p>
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-right text-sm tabular-nums text-slate-900">
                                    {{ $row['cover_pence'] > 0 ? $money($row['cover_pence']) : '—' }}</td>
                                <td class="px-5 py-3 text-right text-sm tabular-nums text-slate-500">{{ $money($row['server_cost_pence']) }}</td>
                                <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-slate-900">{{ $money($row['subtotal_pence']) }}</td>
                                <td class="px-5 py-3 text-sm">
                                    <details>
                                        <summary class="cursor-pointer text-slate-700">
                                            @if ($row['negotiated'])
                                                <x-badge tone="purple">Negotiated</x-badge>
                                            @else
                                                Standard
                                            @endif
                                            <span class="text-xs text-slate-500">{{ $percent($row['terms']->managementPercent) }}, min
                                                {{ $money($row['terms']->managementMinimumPence) }}, cover
                                                +{{ $percent($row['terms']->coverMarginPercent) }}</span>
                                        </summary>
                                        <form method="POST" action="{{ route('admin.revenue.terms', $row['user']) }}" class="mt-3 w-64 space-y-2">
                                            @csrf
                                            @method('PUT')
                                            @foreach ([['management_fee_percent', 'Management fee %', $row['user']->management_fee_percent, $defaults->managementPercent], ['management_fee_minimum', 'Minimum fee £', $row['user']->management_fee_minimum_pence !== null ? $row['user']->management_fee_minimum_pence / 100 : null, $defaults->managementMinimumPence / 100], ['cover_margin_percent', '24/7 cover margin %', $row['user']->cover_margin_percent, $defaults->coverMarginPercent]] as [$name, $label, $value, $placeholder])
                                                <div>
                                                    <x-label :for="$name . '-' . $row['user']->id">{{ $label }}</x-label>
                                                    <input id="{{ $name }}-{{ $row['user']->id }}" name="{{ $name }}" type="number"
                                                        step="0.01" min="0" value="{{ $value }}" placeholder="{{ $placeholder }} (standard)"
                                                        class="w-full rounded-lg border-slate-200 text-sm">
                                                </div>
                                            @endforeach
                                            <p class="text-xs text-slate-500">Leave a box empty to use the standard rate.</p>
                                            <x-button type="submit" size="sm" variant="secondary">Save terms</x-button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-slate-50">
                        <tr>
                            <td class="px-5 py-3 text-sm font-semibold text-slate-900">Total</td>
                            <td></td>
                            <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-slate-900">{{ $money($totals['management_fee_pence']) }}
                            </td>
                            <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-slate-900">{{ $money($totals['cover_pence']) }}</td>
                            <td class="px-5 py-3 text-right text-sm tabular-nums text-slate-500">{{ $money($totals['server_cost_pence']) }}</td>
                            <td class="px-5 py-3 text-right text-sm font-semibold tabular-nums text-slate-900">{{ $money($totals['subtotal_pence']) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </x-card>
</x-app-layout>
