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
    $addLabel = 'Add ' . $blockGb . ' GB (' . $money($storage['block_price_pence']) . '/mo)';
@endphp
<x-card id="plan" class="mb-6 scroll-mt-6" title="Plan limits & add-ons"
    subtitle="What this site's plan includes, how much of it is used this month, and the storage you've added.">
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
                        <p class="mt-1.5 text-xs text-slate-500">Unique visitors, not page requests. Resets on the 1st.</p>
                    @endif
                </div>
            @endif

            @if ($bandwidthAllowanceMb > 0)
                <div data-plan-limit="bandwidth">
                    <x-usage-meter label="Bandwidth this month" unit="GB" :used="$stats['current_bandwidth_mb'] / 1024" :quota="$bandwidthAllowanceMb / 1024" :decimals="2" />
                    <p class="mt-1.5 text-xs text-slate-500">
                        {{ $gb($bandwidthAllowanceMb) }} included.
                        @if ($cdnBillingEstimate['enabled'])
                            Extra is billed at {{ $money($cdnBillingEstimate['price_pence_per_gb']) }}/GB, see CDN billing below.
                        @endif
                    </p>
                </div>
            @endif
        </div>

        <div class="rounded-2xl border border-purple-100 bg-purple-50/60 p-4" data-storage-addons>
            <div class="flex items-center gap-2">
                <iconify-icon icon="lucide:hard-drive-download" class="text-lg text-purple-700"></iconify-icon>
                <p class="text-sm font-semibold text-slate-900">Storage add-ons</p>
            </div>
            <p class="mt-1 text-xs text-slate-600">Each add-on adds {{ $blockGb }} GB to this site's storage for
                {{ $money($storage['block_price_pence']) }}/mo.</p>

            <dl class="mt-4 space-y-2 text-sm">
                <div class="flex justify-between">
                    <dt class="text-slate-600">Included in plan</dt>
                    <dd class="font-medium text-slate-900">{{ $gb($includedMb) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-slate-600">Add-ons</dt>
                    <dd class="font-medium text-slate-900">{{ $storage['addon_blocks'] }} × {{ $blockGb }} GB</dd>
                </div>
                <div class="flex justify-between border-t border-purple-100 pt-2">
                    <dt class="text-slate-600">Total allowance</dt>
                    <dd class="font-semibold text-slate-900">{{ $gb($storage['quota_mb']) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-slate-600">Add-on cost</dt>
                    <dd class="font-medium text-slate-900">{{ $money($storage['addon_price_pence']) }}/mo</dd>
                </div>
            </dl>

            @if ($canManage)
                <form method="POST" action="{{ route('sites.storage.buy', $site->slug) }}" class="mt-4">
                    @csrf
                    <input type="hidden" name="blocks" value="1">
                    <x-button variant="primary" size="sm" class="w-full">{{ $addLabel }}</x-button>
                </form>
                @if ($storage['addon_blocks'] > 0)
                    <form method="POST" action="{{ route('sites.storage.remove', $site->slug) }}" class="mt-2"
                        onsubmit="return confirm('Remove a {{ $blockGb }} GB storage add-on?')">
                        @csrf
                        <input type="hidden" name="blocks" value="1">
                        <button type="submit" class="w-full text-center text-xs text-slate-500 hover:text-slate-900">Remove an add-on</button>
                    </form>
                @endif
            @endif

            <div class="mt-4 border-t border-purple-100 pt-3 text-xs text-slate-600">
                <div class="flex items-center justify-between">
                    <span>Redis cache <span class="text-emerald-700">free</span></span>
                    <span class="font-medium text-slate-900">{{ $site->redis_enabled ? 'On' : 'Off' }}</span>
                </div>
                <a href="{{ route('sites.settings', $site->slug) }}#add-ons" class="mt-1 inline-block font-medium text-purple-700 hover:text-purple-900">Manage
                    service add-ons in Settings</a>
            </div>
        </div>
    </div>
</x-card>
