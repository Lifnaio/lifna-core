@php
    $gb = fn(float $mb): string => number_format($mb / 1024, 1) . ' GB';
    $money = fn(int $pence): string => '£' . number_format($pence / 100, 2);
    $includedMb = $storage['included_mb'];
    $blockGb = number_format($storage['block_mb'] / 1024, 0);
    $visitorsUsed = $stats['current_unique_visitors'];
    $visitorAllowance = $stats['visitor_allowance'];
    $bandwidthAllowanceMb = $cdnBillingEstimate['enabled'] ? $cdnBillingEstimate['included_gb'] * 1024 : $stats['bandwidth_allowance_mb'];
    $canManage = auth()->user()?->can('update', $site);
    $allowanceLine =
        'One shared allowance: ' .
        $gb($includedMb) .
        ' included' .
        ($storage['addon_blocks'] > 0 ? ' + ' . $gb($storage['addon_mb']) . ' from add-ons = ' . $gb($storage['quota_mb']) : '') .
        '.';
    $requestUrl = fn(string $subject): string => route('support.create', [
        'type' => 'billing_issue',
        'site_id' => $site->id,
        'subject' => $subject . ' for ' . $site->name,
    ]);
    $requestLabel = 'Request a higher limit';
    $visitorLine =
        number_format($visitorAddon['included']) .
        ' included' .
        ($visitorAddon['addon_blocks'] > 0
            ? ' + ' .
                number_format($visitorAddon['addon_blocks'] * $visitorAddon['block_size']) .
                ' from add-ons = ' .
                number_format($visitorAddon['allowance'])
            : '') .
        '. Unique visitors, not page requests. Resets on the 1st.';
    $meilisearchPricePence = config()->integer('lifna.meilisearch.price_pence');
    $rabbitmqPricePence = config()->integer('lifna.rabbitmq.price_pence');
    $addonTotalPence =
        $storage['addon_price_pence'] +
        $visitorAddon['addon_price_pence'] +
        ($site->meilisearch_enabled ? $meilisearchPricePence : 0) +
        ($site->rabbitmq_enabled ? $rabbitmqPricePence : 0);
    $raise = [
        'bandwidth' => $cdnBillingEstimate['enabled']
            ? 'Nothing to buy. Extra bandwidth is billed automatically at ' .
                $money($cdnBillingEstimate['price_pence_per_gb']) .
                '/GB, shown under CDN billing below.'
            : 'Higher bandwidth limits are set up by our team.',
    ];
@endphp
<x-card id="plan" class="mb-6 scroll-mt-6" title="Plan limits & add-ons"
    subtitle="What this site's plan includes, how much is used this month, and how to get more of each.">
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-5 lg:col-span-2">
            <div data-plan-limit="storage">
                <x-usage-meter label="Storage (database + files)" unit="MB" :used="$storage['used_mb']" :quota="$storage['quota_mb']" :segments="[
                    ['label' => 'Database', 'value' => $storage['db_mb'], 'tone' => 'primary'],
                    ['label' => 'Files', 'value' => $storage['files_mb'], 'tone' => 'secondary'],
                ]" />
                <p class="mt-1.5 text-xs text-slate-500">
                    {{ $allowanceLine }}
                    Deploys pause at {{ number_format(config('lifna.storage.hard_block_at', 1.1) * 100) }}%.
                </p>
                @include('sites._addon_stepper', [
                    'addon' => 'storage',
                    'blocks' => $storage['addon_blocks'],
                    'unit' => $blockGb . ' GB',
                    'pricePence' => $storage['block_price_pence'],
                    'blockedReason' => $removalBlocked['storage'],
                ])
            </div>

            @if ($visitorAllowance > 0)
                <div data-plan-limit="visitors">
                    @if ($visitorsUsed === null)
                        <div class="flex items-center justify-between text-xs text-slate-500">
                            <span class="font-medium text-slate-700">Visitors this month</span>
                            <span>— / {{ number_format($visitorAllowance) }}</span>
                        </div>
                        <p class="mt-1.5 text-xs text-slate-500">Counted daily once the CDN is connected.</p>
                    @else
                        <x-usage-meter label="Visitors this month" unit="visitors" :used="(float) $visitorsUsed" :quota="(float) $visitorAllowance" :decimals="0" />
                        <p class="mt-1.5 text-xs text-slate-500">{{ $visitorLine }}</p>
                    @endif
                    @include('sites._addon_stepper', [
                        'addon' => 'visitors',
                        'blocks' => $visitorAddon['addon_blocks'],
                        'unit' => number_format($visitorAddon['block_size']) . ' visitors',
                        'pricePence' => $visitorAddon['block_price_pence'],
                        'blockedReason' => $removalBlocked['visitors'],
                    ])
                </div>
            @endif

            @if ($bandwidthAllowanceMb > 0)
                <div data-plan-limit="bandwidth">
                    <x-usage-meter label="Bandwidth this month" unit="GB" :used="$stats['current_bandwidth_mb'] / 1024" :quota="$bandwidthAllowanceMb / 1024" :decimals="2" />
                    <p class="mt-1.5 text-xs text-slate-500">{{ $gb($bandwidthAllowanceMb) }} included each month.</p>
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs" data-raise="bandwidth">
                        <span class="text-slate-600"><span class="font-medium text-slate-800">Need more?</span> {{ $raise['bandwidth'] }}</span>
                        @unless ($cdnBillingEstimate['enabled'])
                            <a href="{{ $requestUrl('Raise bandwidth limit') }}" class="font-semibold text-purple-700 hover:text-purple-900">{{ $requestLabel }}</a>
                        @endunless
                    </div>
                </div>
            @endif
        </div>

        <div class="rounded-2xl border border-purple-100 bg-purple-50/60 p-4" data-storage-addons>
            <div class="flex items-center gap-2">
                <iconify-icon icon="lucide:package-plus" class="text-lg text-purple-700"></iconify-icon>
                <p class="text-sm font-semibold text-slate-900">Your add-ons</p>
            </div>
            <p class="mt-1 text-xs text-slate-600">Add or remove them next to each limit. Changes apply straight away and are prorated on your next invoice.</p>

            <dl class="mt-4 space-y-2 text-sm">
                <div class="flex justify-between">
                    <dt class="text-slate-600">Storage add-ons</dt>
                    <dd class="font-medium text-slate-900">{{ $storage['addon_blocks'] }} × {{ $blockGb }} GB</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-slate-600">Visitor add-ons</dt>
                    <dd class="font-medium text-slate-900">{{ $visitorAddon['addon_blocks'] }} × {{ number_format($visitorAddon['block_size']) }}</dd>
                </div>
                @if ($site->meilisearch_enabled)
                    <div class="flex justify-between">
                        <dt class="text-slate-600">Meilisearch</dt>
                        <dd class="font-medium text-slate-900">{{ $money($meilisearchPricePence) }}/mo</dd>
                    </div>
                @endif
                @if ($site->rabbitmq_enabled)
                    <div class="flex justify-between">
                        <dt class="text-slate-600">RabbitMQ</dt>
                        <dd class="font-medium text-slate-900">{{ $money($rabbitmqPricePence) }}/mo</dd>
                    </div>
                @endif
                <div class="flex justify-between border-t border-purple-100 pt-2">
                    <dt class="text-slate-600">Add-on cost</dt>
                    <dd class="font-semibold text-slate-900">{{ $money($addonTotalPence) }}/mo</dd>
                </div>
            </dl>

            <div class="mt-4 border-t border-purple-100 pt-3 text-xs text-slate-600">
                <div class="flex items-center justify-between">
                    <span>Redis cache <span class="text-emerald-700">free</span></span>
                    <span class="font-medium text-slate-900">{{ $site->redis_enabled ? 'On' : 'Off' }}</span>
                </div>
                <p class="mt-1 text-slate-500">Faster page loads, no extra cost.</p>
                <a href="{{ route('sites.settings', $site->slug) }}#add-ons"
                    class="mt-1 inline-block font-medium text-purple-700 hover:text-purple-900">{{ $site->redis_enabled ? 'Manage Redis cache' : 'Turn on Redis cache' }}</a>
            </div>
            <div class="mt-3 border-t border-purple-100 pt-3 text-xs text-slate-600" data-addon="meilisearch">
                <div class="flex items-center justify-between">
                    <span>Meilisearch <span class="text-purple-700">{{ $money($meilisearchPricePence) }}/mo</span></span>
                    <span class="font-medium text-slate-900">{{ $site->meilisearch_enabled ? 'On' : 'Off' }}</span>
                </div>
                <p class="mt-1 text-slate-500">
                    Site search with its own engine in each environment, {{ config('lifna.meilisearch.memory') }} memory each. Paid plans only.
                    @if ($site->meilisearch_enabled && $site->currentUsage)
                        Search indexes use {{ number_format($site->currentUsage->search_size_bytes / 1024 / 1024, 1) }} MB.
                    @endif
                </p>
                <a href="{{ route('sites.settings', $site->slug) }}#add-ons"
                    class="mt-1 inline-block font-medium text-purple-700 hover:text-purple-900">{{ $site->meilisearch_enabled ? 'Manage Meilisearch' : 'Turn on Meilisearch' }}</a>
            </div>
            <div class="mt-3 border-t border-purple-100 pt-3 text-xs text-slate-600" data-addon="rabbitmq">
                <div class="flex items-center justify-between">
                    <span>RabbitMQ <span class="text-purple-700">{{ $money($rabbitmqPricePence) }}/mo</span></span>
                    <span class="font-medium text-slate-900">{{ $site->rabbitmq_enabled ? 'On' : 'Off' }}</span>
                </div>
                <p class="mt-1 text-slate-500">
                    A message broker for Drupal queues with its own instance in each environment, {{ config('lifna.rabbitmq.memory') }} memory each. Paid plans
                    only.
                </p>
                <a href="{{ route('sites.settings', $site->slug) }}#add-ons"
                    class="mt-1 inline-block font-medium text-purple-700 hover:text-purple-900">{{ $site->rabbitmq_enabled ? 'Manage RabbitMQ' : 'Turn on RabbitMQ' }}</a>
            </div>
        </div>
    </div>
</x-card>
