@php
    /** @var array{rows: \Illuminate\Support\Collection<int, array<string, mixed>>, total_pence: int} $summary */
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $size = fn(float $mb): string => $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb, 0) . ' MB';
    $serverCosts = $serverCosts ?? [];
    $subscriptionCost = $subscriptionCost ?? null;
    $subscriptionNote = ($subscriptionCost['note'] ?? null) === null ? '' : ', ' . $subscriptionCost['note'];
    $badgeTone = ['purple' => 'neutral', 'success' => 'success', 'warning' => 'warning', 'neutral' => 'neutral'];
    $grandTotal = $summary['total_pence'] + array_sum(array_column($serverCosts, 'pence')) + ($subscriptionCost['pence'] ?? 0);
@endphp
<div data-spend-section="{{ $headingId }}">
    <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="{{ $headingId }}" class="text-sm font-semibold text-fg">{{ $title }}</h2>
        <span class="text-xs text-fg-muted">{{ $subtitle }}</span>
    </div>
    @if ($summary['rows']->isEmpty())
        <div class="rounded-card border border-line bg-surface">
            <x-lifna::empty-state icon="lucide:globe" title="No sites yet" description="Sites you create here show their usage and monthly cost in this table.">
                <x-slot:action>
                    <x-lifna::button :href="route('sites.create')" icon="lucide:plus" size="sm">New site</x-lifna::button>
                </x-slot:action>
            </x-lifna::empty-state>
        </div>
    @else
        <x-lifna::table :caption="$title" data-spend-table>
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Site</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Server</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Visitors this month</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Storage now</th>
                    <th scope="col" class="px-4 py-2.5 text-right font-medium">Cost this month</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($summary['rows'] as $row)
                    @php
                        $site = $row['site'];
                        $onServer = $row['plan'] === 'server';
                        $planLabel = $row['plan_label'];
                        if ($row['plan'] === 'trial' && $site->trial_ends_at && $site->trial_ends_at->isFuture()) {
                            $daysLeft = (int) ceil(now()->diffInDays($site->trial_ends_at));
                            $planLabel = 'Per-site trial, ' . $daysLeft . ' ' . str('day')->plural($daysLeft) . ' left';
                        }
                        $visitorPct =
                            $row['visitor_allowance'] > 0 && $row['unique_visitors'] !== null
                                ? min(100, ($row['unique_visitors'] / $row['visitor_allowance']) * 100)
                                : 0;
                        $storagePct = $row['storage_quota_mb'] > 0 ? min(100, ((float) $row['storage_mb'] / $row['storage_quota_mb']) * 100) : 0;
                        $barTone = fn(float $pct): string => $pct >= 100 ? 'bg-danger-solid' : ($pct >= 80 ? 'bg-warning-solid' : 'bg-fg');
                        // Allowances come with the earlier per-site plan only; a server's sites are limited by the server.
                        $hasAllowance = $row['visitor_allowance'] !== null;
                        $visitors =
                            $row['unique_visitors'] === null
                                ? ($row['gone_live']
                                    ? 'Not counted yet'
                                    : 'Not live yet')
                                : number_format($row['unique_visitors']) . ($hasAllowance ? ' of ' . number_format($row['visitor_allowance']) : '');
                        $storage =
                            $row['storage_mb'] === null
                                ? 'Not measured'
                                : $size($row['storage_mb']) . ($hasAllowance ? ' of ' . $size($row['storage_quota_mb']) : '');
                        $host = parse_url($site->main_url, PHP_URL_HOST) ?: $site->slug;
                        $sharing = array_filter($serverCosts, fn(array $cost): bool => isset($cost['shares'][$site->id]));
                        $sharePence = array_sum(array_map(fn(array $cost): int => $cost['shares'][$site->id], $sharing));
                        $shareText = $row['total_pence'] > 0 ? $money($sharePence) . ' server share' : 'Server share';
                    @endphp
                    <tr data-spend-row="{{ $site->slug }}">
                        <td data-primary class="px-4 py-3">
                            <a href="{{ route('sites.usage', $site->slug) }}"
                                class="font-medium text-fg hover:underline hover:underline-offset-4">{{ $site->name }}</a>
                            <span class="mt-0.5 block text-xs text-fg-muted">{{ $host }}</span>
                        </td>
                        <td data-label="Server" class="px-4 py-3">
                            <span class="flex min-w-0 flex-col items-start gap-1">
                                @include('sites._servers')
                                @unless ($onServer)
                                    <x-lifna::badge :tone="$badgeTone[$row['plan_tone']] ?? 'neutral'">{{ $planLabel }}</x-lifna::badge>
                                @endunless
                            </span>
                        </td>
                        <td data-label="Visitors this month" class="px-4 py-3">
                            <span @class([
                                'text-xs',
                                'font-mono' => $row['unique_visitors'] !== null,
                                'text-fg-muted' => $row['unique_visitors'] === null,
                            ]) data-spend-visitors>{{ $visitors }}</span>
                            @if ($hasAllowance && $row['unique_visitors'] !== null)
                                <span class="mt-1.5 block h-1 max-w-32 overflow-hidden rounded-full bg-subtle" aria-hidden="true"><span
                                        class="block h-full rounded-full {{ $barTone($visitorPct) }}" style="width: {{ $visitorPct }}%"></span></span>
                            @endif
                        </td>
                        <td data-label="Storage now" class="px-4 py-3">
                            <span @class([
                                'text-xs',
                                'font-mono' => $row['storage_mb'] !== null,
                                'text-fg-muted' => $row['storage_mb'] === null,
                            ])>{{ $storage }}</span>
                            @if ($hasAllowance && $row['storage_mb'] !== null)
                                <span class="mt-1.5 block h-1 max-w-32 overflow-hidden rounded-full bg-subtle" aria-hidden="true"><span
                                        class="block h-full rounded-full {{ $barTone($storagePct) }}" style="width: {{ $storagePct }}%"></span></span>
                            @endif
                        </td>
                        <td data-label="Cost this month" class="px-4 py-3 sm:text-right">
                            <span
                                class="font-mono text-xs">{{ $onServer && $sharing === [] && $row['total_pence'] === 0 ? 'No site charge' : $money($row['total_pence'] + $sharePence) }}</span>
                            @if ($sharing !== [])
                                <span class="mt-0.5 block text-xs text-fg-muted" data-spend-share>{{ $shareText }}</span>
                            @endif
                            @if ($row['discount_pence'] > 0)
                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $money($row['discount_pence']) }} off</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <p class="mt-2 text-right text-sm"><span class="text-fg-muted">{{ $totalLabel ?? 'Estimated total this month' }}</span> <span
                class="ml-3 font-mono font-medium text-fg" data-spend-total>{{ $money($grandTotal) }}</span></p>
        @if ($serverCosts !== [] || $subscriptionCost !== null)
            <ul class="mt-1 space-y-1 text-right text-xs text-fg-muted">
                @if ($subscriptionCost !== null)
                    <li data-spend-subscription>Includes your Lifna {{ $subscriptionCost['plan'] }} subscription: <span
                            class="font-mono text-fg">{{ $money($subscriptionCost['pence']) }}</span>{{ $subscriptionNote }}</li>
                @endif
                @foreach ($serverCosts as $cost)
                    <li data-spend-server="{{ $cost['server']->slug }}">Includes {{ $cost['server']->name }}, server billed by Lifna: <span
                            class="font-mono text-fg">{{ $money($cost['pence']) }}</span>{{ $cost['billed_from'] ? ' from ' . \Illuminate\Support\Carbon::parse($cost['billed_from'])->format('j M') . ', then ' . $money($cost['full_month_pence']) . ' a month' : '' }}
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
