@props(['site'])
@php
    $statusTone = match ($site->status) {
        'active' => 'success',
        'provisioning' => 'info',
        'failed' => 'danger',
        'billing_required' => 'warning',
        default => 'neutral',
    };
    $billingLabel = match ($site->billing_status) {
        'active' => '£' . number_format(config('lifna.base_price_pence') / 100, 0) . '/mo',
        'exempt' => 'No billing',
        'server' => 'Server plan',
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
    $queuedDeployCount = $site->queued_deployments_count ?? $site->queuedDeployments()->count();
    $openSecurityCount = $site->open_pilot_tasks_count ?? $site->openPilotTasks()->count();
    $usagePct = null;
    if ($site->currentUsage && method_exists($site->currentUsage, 'visitsPercent')) {
        $usagePct = (int) min(100, $site->currentUsage->visitsPercent());
    }
@endphp
<a href="{{ route('sites.show', $site->slug) }}"
    class="group bg-surface rounded-xl border border-line hover:border-accent-line hover:shadow-md shadow-sm shadow-slate-200/50 transition-all p-5 block focus:outline-none focus:ring-2 focus:ring-accent/30"
    aria-label="Manage {{ $site->name }}">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <h3 class="font-semibold text-fg text-sm truncate group-hover:text-accent-fg">{{ $site->name }}</h3>
            <p class="text-xs text-fg-muted mt-0.5 truncate font-mono">{{ $site->custom_domain ?: $site->slug . '.' . config('lifna.domain') }}</p>
        </div>
        <x-badge :tone="$statusTone" :pulse="$site->status === 'provisioning'">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</x-badge>
    </div>

    @if ($queuedDeployCount > 0 || $openSecurityCount > 0)
        <div class="mt-3 flex flex-wrap gap-1.5">
            @if ($queuedDeployCount > 0)
                <span data-site-deploy-ready
                    class="inline-flex items-center gap-1.5 rounded-full bg-accent-solid px-2.5 py-1 text-xs font-semibold text-accent-on">
                    <iconify-icon icon="lucide:rocket"></iconify-icon>
                    Deploy ready · {{ $queuedDeployCount }} {{ \Illuminate\Support\Str::plural('change', $queuedDeployCount) }} waiting
                </span>
            @endif
            @if ($openSecurityCount > 0)
                <span data-site-security-updates
                    class="inline-flex items-center gap-1.5 rounded-full bg-warning-soft px-2.5 py-1 text-xs font-semibold text-warning-fg">
                    <iconify-icon icon="lucide:shield-alert"></iconify-icon>
                    {{ $openSecurityCount }} security {{ \Illuminate\Support\Str::plural('update', $openSecurityCount) }}
                </span>
            @endif
        </div>
    @endif

    @if ($site->currentUsage && $site->currentUsage->over_limit)
        <div class="mt-3 text-xs text-danger-fg font-medium flex items-center gap-1.5">
            <iconify-icon icon="lucide:alert-triangle"></iconify-icon> Over usage limit
        </div>
    @elseif($site->currentUsage && $site->currentUsage->hasAnyWarning())
        <div class="mt-3 text-xs text-warning-fg font-medium flex items-center gap-1.5">
            <iconify-icon icon="lucide:alert-circle"></iconify-icon> Approaching limit
        </div>
    @endif

    @if ($usagePct !== null)
        <div class="mt-3">
            <div class="flex items-baseline justify-between text-[11px] text-fg-muted mb-1">
                <span>Visits this period</span>
                <span class="tabular-nums">{{ $usagePct }}%</span>
            </div>
            <div class="h-1.5 bg-subtle rounded-full overflow-hidden" role="progressbar" aria-valuenow="{{ $usagePct }}" aria-valuemin="0"
                aria-valuemax="100">
                <div class="h-full transition-all {{ $usagePct >= 100 ? 'bg-danger-solid' : ($usagePct >= 80 ? 'bg-warning-solid' : 'bg-accent-solid') }}"
                    style="width: {{ max(2, $usagePct) }}%"></div>
            </div>
        </div>
    @endif

    <dl class="mt-4 grid grid-cols-2 sm:grid-cols-3 gap-x-4 gap-y-2 text-xs">
        <div>
            <dt class="text-fg-muted">Plan</dt>
            <dd class="mt-0.5 text-fg-muted truncate">{{ $billingLabel }}</dd>
        </div>

        <div>
            <dt class="text-fg-muted">Environments</dt>
            <dd class="mt-0.5 text-fg-muted tabular-nums">
                {{ $envCount ?? '—' }} total
                <span class="text-fg-muted">/ {{ $previewCount }} preview</span>
            </dd>
        </div>

        <div>
            <dt class="text-fg-muted">Last deploy</dt>
            <dd class="mt-0.5 text-fg-muted">
                {{ $prodEnv?->last_deploy_at ? $prodEnv->last_deploy_at->diffForHumans() : $site->last_deploy_at?->diffForHumans() ?? '—' }}
            </dd>
        </div>
    </dl>
</a>
