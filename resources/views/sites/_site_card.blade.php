@props(['site'])
@php
    $statusTone = match ($site->status) {
        'active' => 'success',
        'provisioning' => 'info',
        'failed' => 'danger',
        'billing_required' => 'warning',
        default => 'neutral',
    };
    $billingTone = match ($site->billing_status) {
        'active' => 'success',
        'exempt' => 'success',
        'past_due' => 'warning',
        'restricted', 'suspended' => 'danger',
        'cancelled' => 'neutral',
        default => 'neutral',
    };
    $billingLabel = match ($site->billing_status) {
        'active' => '£' . number_format(config('lifna.base_price_pence') / 100, 0) . '/mo',
        'exempt' => 'No billing',
        'past_due' => 'Payment failed',
        'restricted' => 'Restricted',
        'suspended' => 'Suspended',
        'cancelled' => 'Cancelled',
        'billing_required' => 'Billing required',
        default => $site->isInTrialPeriod() ? 'Free trial' : 'Free',
    };
    $previewCount = $site->relationLoaded('environments') ? $site->environments->where('type', 'preview')->count() : $site->preview_env_count ?? 0;
    $envCount = $site->environments_count ?? ($site->relationLoaded('environments') ? $site->environments->count() : null);
    $prodEnv = $site->relationLoaded('environments') ? $site->environments->firstWhere('type', 'production') : null;
    $usagePct = null;
    if ($site->currentUsage && method_exists($site->currentUsage, 'visitsPercent')) {
        $usagePct = (int) min(100, $site->currentUsage->visitsPercent());
    }
@endphp
<a href="{{ route('sites.show', $site->slug) }}"
    class="group bg-white rounded-2xl border border-slate-200 hover:border-purple-300 hover:shadow-md shadow-sm transition-all p-5 block focus:outline-none focus:ring-2 focus:ring-purple-500/30">
    <div class="flex items-start justify-between gap-3 mb-3">
        <div class="min-w-0">
            <h3 class="font-semibold text-slate-900 text-sm truncate group-hover:text-purple-800">{{ $site->name }}</h3>
            <p class="text-xs text-slate-500 mt-0.5 truncate font-mono">{{ $site->custom_domain ?: $site->slug . '.' . config('lifna.domain') }}</p>
        </div>
        <x-badge :tone="$statusTone" :pulse="$site->status === 'provisioning'">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</x-badge>
    </div>

    @if ($site->currentUsage && $site->currentUsage->over_limit)
        <div class="mb-3 text-xs text-red-700 font-medium flex items-center gap-1.5">
            <iconify-icon icon="lucide:alert-triangle"></iconify-icon> Over usage limit
        </div>
    @elseif($site->currentUsage && $site->currentUsage->hasAnyWarning())
        <div class="mb-3 text-xs text-amber-700 font-medium flex items-center gap-1.5">
            <iconify-icon icon="lucide:alert-circle"></iconify-icon> Approaching limit
        </div>
    @endif

    @if ($usagePct !== null)
        <div class="mb-3">
            <div class="flex items-baseline justify-between text-[11px] text-slate-500 mb-1">
                <span>Visits this period</span>
                <span class="tabular-nums">{{ $usagePct }}%</span>
            </div>
            <div class="h-1.5 bg-slate-100 rounded-full overflow-hidden" role="progressbar" aria-valuenow="{{ $usagePct }}" aria-valuemin="0"
                aria-valuemax="100">
                <div class="h-full transition-all {{ $usagePct >= 100 ? 'bg-red-500' : ($usagePct >= 80 ? 'bg-amber-500' : 'bg-purple-600') }}"
                    style="width: {{ max(2, $usagePct) }}%"></div>
            </div>
        </div>
    @endif

    <dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
        <div class="flex items-center gap-1 text-slate-500"><iconify-icon icon="lucide:credit-card" class="text-xs"></iconify-icon>Plan</div>
        <dd class="text-right"><x-badge :tone="$billingTone">{{ $billingLabel }}</x-badge></dd>

        <div class="flex items-center gap-1 text-slate-500"><iconify-icon icon="lucide:rocket" class="text-xs"></iconify-icon>Last deploy</div>
        <dd class="text-right text-slate-700">
            {{ $prodEnv?->last_deploy_at ? $prodEnv->last_deploy_at->diffForHumans() : $site->last_deploy_at?->diffForHumans() ?? '—' }}</dd>

        <div class="flex items-center gap-1 text-slate-500"><iconify-icon icon="lucide:git-branch" class="text-xs"></iconify-icon>Environments</div>
        <dd class="text-right text-slate-700 tabular-nums">{{ $envCount ?? '—' }} <span class="text-slate-400">({{ $previewCount }} preview)</span></dd>
    </dl>

    <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-xs">
        <span class="text-slate-500 font-mono">{{ $site->slug }}</span>
        <span class="text-purple-700 font-medium group-hover:underline inline-flex items-center gap-1">
            Manage <iconify-icon icon="lucide:arrow-right" class="text-xs"></iconify-icon>
        </span>
    </div>
</a>
