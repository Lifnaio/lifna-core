@php
    /** @var array{rows: \Illuminate\Support\Collection<int, array<string, mixed>>, total_pence: int} $summary */
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $size = fn(float $mb): string => $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb, 0) . ' MB';
@endphp
<x-card :title="$title" :subtitle="$subtitle" padding="p-0">
    @if ($summary['rows']->isEmpty())
        <x-empty-state icon="lucide:globe" title="No sites yet" description="Sites you create here show their usage and monthly cost in this table.">
            <x-slot:action>
                <x-button :href="route('sites.create')" icon="lucide:plus" size="sm">Create site</x-button>
            </x-slot:action>
        </x-empty-state>
    @else
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-line text-sm" data-spend-table>
                <thead class="bg-subtle text-left text-xs font-medium uppercase tracking-wide text-fg-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3">Site</th>
                        <th scope="col" class="px-5 py-3">Plan</th>
                        <th scope="col" class="px-5 py-3">Visitors</th>
                        <th scope="col" class="px-5 py-3">Storage</th>
                        <th scope="col" class="px-5 py-3 text-right">Plan price</th>
                        <th scope="col" class="px-5 py-3 text-right">Add-ons</th>
                        <th scope="col" class="px-5 py-3 text-right">CDN overage</th>
                        <th scope="col" class="px-5 py-3 text-right">This month</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($summary['rows'] as $row)
                        @php
                            $visitorPct = $row['visitor_allowance'] > 0 ? min(100, ($row['unique_visitors'] / $row['visitor_allowance']) * 100) : 0;
                            $storagePct = $row['storage_quota_mb'] > 0 ? min(100, ($row['storage_mb'] / $row['storage_quota_mb']) * 100) : 0;
                            $barTone = fn(float $pct): string => $pct >= 100 ? 'bg-danger-solid' : ($pct >= 80 ? 'bg-warning-solid' : 'bg-accent-solid');
                        @endphp
                        <tr data-spend-row="{{ $row['site']->slug }}">
                            <td class="px-5 py-3">
                                <a href="{{ route('sites.usage', $row['site']->slug) }}"
                                    class="font-semibold text-fg hover:text-accent-fg">{{ $row['site']->name }}</a>
                                <p class="text-xs text-fg-muted">{{ $row['site']->slug }}</p>
                            </td>
                            <td class="px-5 py-3"><x-badge :tone="$row['plan_tone']">{{ $row['plan_label'] }}</x-badge></td>
                            <td class="px-5 py-3">
                                <p class="tabular-nums text-fg">{{ number_format($row['unique_visitors']) }} <span class="text-fg-muted">/
                                        {{ number_format($row['visitor_allowance']) }}</span></p>
                                <div class="mt-1 h-1.5 w-28 overflow-hidden rounded-full bg-subtle">
                                    <div class="h-full rounded-full {{ $barTone($visitorPct) }}" style="width: {{ $visitorPct }}%"></div>
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <p class="tabular-nums text-fg">{{ $size($row['storage_mb']) }} <span class="text-fg-muted">/
                                        {{ $size($row['storage_quota_mb']) }}</span></p>
                                <div class="mt-1 h-1.5 w-28 overflow-hidden rounded-full bg-subtle">
                                    <div class="h-full rounded-full {{ $barTone($storagePct) }}" style="width: {{ $storagePct }}%"></div>
                                </div>
                            </td>
                            <td class="px-5 py-3 text-right tabular-nums text-fg-muted">
                                {{ $money($row['plan_pence']) }}
                                @if ($row['discount_pence'] > 0)
                                    <p class="text-xs text-accent-fg">{{ $money($row['discount_pence']) }} off</p>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-right tabular-nums text-fg-muted">{{ $money($row['addons_pence']) }}</td>
                            <td class="px-5 py-3 text-right tabular-nums text-fg-muted">{{ $money($row['overage_pence']) }}</td>
                            <td class="px-5 py-3 text-right font-semibold tabular-nums text-fg">{{ $money($row['total_pence']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-subtle">
                    <tr>
                        <th scope="row" colspan="7" class="px-5 py-3 text-right text-sm font-medium text-fg-muted">Estimated total this month</th>
                        <td class="px-5 py-3 text-right font-bold tabular-nums text-fg" data-spend-total>{{ $money($summary['total_pence']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</x-card>
