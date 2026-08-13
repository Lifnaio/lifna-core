@php
    $activeAction = $site
        ->actions()
        ->whereIn('status', ['pending', 'running'])
        ->latest('id')
        ->first();
    $hasActiveAction = (bool) $activeAction;
    $deployCount = $site->deployments()->count();
    $envs = $site->environments;
    $prodEnv = $envs->firstWhere('type', 'production');
    $devEnv = $envs->firstWhere('type', 'development');
    $previews = $envs->where('type', 'preview')->sortBy('name')->values();
    $branchList = collect($branches ?? [])
        ->filter()
        ->unique()
        ->values();
    $activeBranches = $envs->pluck('branch')->filter()->unique()->values();
    $inactiveBranches = $branchList->reject(fn($branch) => $activeBranches->contains($branch))->values();
    $previewMax = (int) config('lifna.max_preview_environments');
    $recentActions = $site->actions()->with('environment', 'user')->take(15)->get();
    $storage = app(\App\Services\UsageService::class)->storageStatus($site);
    $blockMb = (int) config('lifna.storage.block_mb');
    $monthlyPriceLabel = '£' . number_format(config('lifna.base_price_pence') / 100, 0) . '/mo';
    $projectVarCount = count($site->getEnvVarsDecrypted());
    $updatePolicyLabel =
        [
            'security' => 'Security only',
            'stable' => 'Stable releases',
            'rc' => 'Stable releases',
        ][$site->update_policy ?? 'security'] ?? 'Security only';
    $statusTone = match ($site->status) {
        'active' => 'success',
        'provisioning' => 'info',
        'failed' => 'danger',
        'billing_required' => 'warning',
        default => 'neutral',
    };
    $emailStatus = !$site->email_sending_enabled ? 'Disabled' : ($site->email_use_platform_relay ? 'Lifna relay' : 'Custom SMTP');
    $isFreeTrial = $site->isFree() && $site->isInTrialPeriod();
    $planCardTitle = $isFreeTrial ? 'Live trial' : 'Activate Live';
    $planCardSubtitle = $isFreeTrial
        ? 'Your trial is active. Switch to Live when this site is ready for production traffic.'
        : 'Unlock the production features this site needs before launch.';
    $planPriceLabel = $monthlyPriceLabel;
    $planPriceQualifier = $isFreeTrial ? 'after trial' : null;
    $planBadgeLabel = $isFreeTrial && $site->trial_ends_at ? 'Trial ends ' . $site->trial_ends_at->format('d M') : 'Free plan';
    $planFeatureCopy = $isFreeTrial
        ? 'Keeps custom domains, SSL, MariaDB, and production limits available on this site.'
        : 'Adds custom domains, SSL, MariaDB, and production limits to this site.';
    $customDomainTarget = $site->hasBunnyCdn() && $site->bunnyDnsTarget() ? $site->bunnyDnsTarget() : $site->slug . '.' . config('lifna.domain');
    $siteDomains = $site->domains;
    if ($siteDomains->isEmpty() && $site->custom_domain) {
        $siteDomains = collect([
            (object) [
                'id' => null,
                'domain' => $site->custom_domain,
                'is_primary' => true,
                'verified' => $site->custom_domain_verified,
                'domain_status' => $site->domain_status,
                'ssl_status' => $site->ssl_status,
                'check_error' => $site->domain_check_error,
                'last_checked_at' => $site->domain_last_checked_at,
            ],
        ]);
    }
    $primaryDomain = $siteDomains->firstWhere('is_primary', true);
    $currentUsage = $site->currentUsage;
    $usageLimitDetails = $currentUsage?->activeLimitDetails() ?? [];
    $usageLimitSummary = collect($usageLimitDetails)->pluck('summary')->join(', ', ' and ');
@endphp
<x-app-layout :title="$site->name" :currentSite="$site">
    {{-- The live-action-strip below polls actions.json directly. Only fall
         back to a full reload when the site is provisioning but has no
         active action row to poll. --}}
    @if ($site->status === 'provisioning' && !$hasActiveAction)
        <script>
            window.lifnaAutoRefreshSeconds = 8;
        </script>
    @endif

    <x-page-header :title="$site->name" icon="lucide:globe" :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => $site->name]]">
        <x-slot:meta>
            <x-badge :tone="$statusTone" :pulse="$site->status === 'provisioning'">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</x-badge>
            @if ($prodEnv)
                <a href="{{ route('environments.open', [$site->slug, $prodEnv->slug]) }}" target="_blank"
                    class="text-purple-700 hover:underline inline-flex items-center gap-1">
                    {{ $site->main_url }} <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
                </a>
            @else
                <a href="{{ $site->main_url }}" target="_blank" class="text-purple-700 hover:underline inline-flex items-center gap-1">
                    {{ $site->main_url }} <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
                </a>
            @endif
        </x-slot:meta>
        <x-slot:actions>
            @if ($site->git_repository_url)
                <x-button variant="secondary" icon="lucide:github" :href="$site->git_repository_url" target="_blank" rel="noopener">Repository</x-button>
            @endif
            @if ($site->status === 'active' && $site->productionEnvironment)
                <x-button variant="primary" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $site->productionEnvironment->slug])" target="_blank" rel="noopener">Open
                    site</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- "What's next?" panel for first-time / unconfigured sites --}}
    @if ($deployCount === 0 && $site->status === 'active')
        <x-card padding="px-5 py-4" class="mb-5 border-purple-200 bg-purple-50">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-start gap-3">
                    <div class="w-10 h-10 rounded-xl bg-purple-700 flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:sparkles" class="text-white text-xl"></iconify-icon>
                    </div>
                    <div>
                        <p class="font-semibold text-slate-900">Finish the Drupal installer first.</p>
                        <p class="mt-1 text-sm text-slate-600">After the site is installed, add a test environment and configure production settings.</p>
                    </div>
                </div>
                <x-button variant="primary" icon="lucide:external-link" :href="$prodEnv ? route('environments.open', [$site->slug, $prodEnv->slug]) : $site->main_url" target="_blank" rel="noopener">Open installer</x-button>
            </div>
        </x-card>
    @endif

    {{-- Billing banners --}}
    @if (in_array($site->billing_status, ['past_due', 'restricted', 'suspended', 'cancelled']))
        @php
            $bannerCopy = match ($site->billing_status) {
                'past_due' => ['Payment failed. Please update your card — deploys will be blocked in 7 days.', 'warning'],
                'restricted' => ['Deploys and domain changes are blocked due to unpaid invoices. Update your card to restore access.', 'warning'],
                'suspended' => ['This site is suspended for non-payment. Update your card to bring it back online.', 'danger'],
                'cancelled' => ['This site has been cancelled.', 'neutral'],
            };
        @endphp
        <x-card :tone="$bannerCopy[1]" padding="px-5 py-4" class="mb-5">
            <div class="flex items-center gap-3">
                <iconify-icon icon="lucide:credit-card" class="text-xl text-amber-700 flex-shrink-0"></iconify-icon>
                <span class="flex-1 text-sm text-slate-900">{{ $bannerCopy[0] }}</span>
                <a href="{{ route('account.show') }}" class="text-sm font-medium underline whitespace-nowrap">Update billing</a>
            </div>
        </x-card>
    @elseif($site->billing_status === 'billing_required')
        <x-card tone="warning" padding="px-5 py-4" class="mb-5">
            <div class="flex items-center gap-3">
                <iconify-icon icon="lucide:alert-triangle" class="text-xl text-amber-700 flex-shrink-0"></iconify-icon>
                <span class="text-sm">Payment method required to activate your custom domain. <a
                        href="{{ route('support.create', ['type' => 'billing_issue']) }}" class="underline font-medium">Contact support</a> or add a payment
                    method.</span>
            </div>
        </x-card>
    @endif

    {{-- Usage warnings --}}
    @if ($currentUsage?->over_limit)
        <x-card tone="danger" padding="px-5 py-4" class="mb-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="flex items-start gap-3">
                    <iconify-icon icon="lucide:alert-triangle" class="mt-0.5 text-lg text-red-700 flex-shrink-0"></iconify-icon>
                    <div>
                        <p class="text-sm font-medium text-red-950">This site has exceeded its usage limits.</p>
                        <p class="mt-1 text-sm text-red-900">
                            {{ $usageLimitSummary !== '' ? $usageLimitSummary . '.' : 'Open the usage page to review the current monthly usage.' }}
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-3 text-sm sm:justify-end">
                    <a href="{{ route('sites.usage', $site->slug) }}" class="font-medium text-red-900 underline whitespace-nowrap">View usage</a>
                    <a href="{{ route('support.create', ['type' => 'billing_issue', 'site_id' => $site->id]) }}"
                        class="font-medium text-red-900 underline whitespace-nowrap">Contact support</a>
                </div>
            </div>
        </x-card>
    @elseif($currentUsage?->hasAnyWarning())
        <x-card tone="warning" padding="px-5 py-4" class="mb-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="flex items-start gap-3">
                    <iconify-icon icon="lucide:alert-circle" class="mt-0.5 text-lg text-amber-700 flex-shrink-0"></iconify-icon>
                    <div>
                        <p class="text-sm font-medium text-amber-950">This site is approaching its usage limits.</p>
                        <p class="mt-1 text-sm text-amber-900">
                            {{ $usageLimitSummary !== '' ? $usageLimitSummary . '.' : 'Open the usage page to review the current monthly usage.' }}
                        </p>
                    </div>
                </div>
                <a href="{{ route('sites.usage', $site->slug) }}" class="text-sm font-medium text-amber-900 underline whitespace-nowrap">View usage</a>
            </div>
        </x-card>
    @endif

    {{-- Live action strip — visible during provisioning, deploys, syncs, etc. --}}
    @if ($hasActiveAction)
        <div class="mb-5">
            <x-live-action-strip :action="$activeAction" :site="$site" />
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-[1fr,320px] gap-6">
        <div class="space-y-5 min-w-0">
            @if ($envs->isEmpty())
                <x-card>
                    <x-empty-state icon="lucide:git-branch" title="No environments yet"
                        description="Provisioning will create your production environment automatically." />
                </x-card>
            @else
                @php
                    $allNonProd = collect([$devEnv])
                        ->filter()
                        ->merge($previews);
                    $nonProdMax = $previewMax;
                    $canAddEnv = $site->canAddTestEnvironment();
                    $envIds = $envs->pluck('id');
                    $childrenByParentId = $allNonProd->groupBy(function ($env) use ($prodEnv, $envIds) {
                        if ($env->source_environment_id && $envIds->contains($env->source_environment_id)) {
                            return $env->source_environment_id;
                        }

                        return $prodEnv?->id ?? 0;
                    });
                    $treeRoots = $prodEnv ? collect([$prodEnv]) : $childrenByParentId->get(0) ?? collect();
                    $showCreateFirstTest = $allNonProd->isEmpty() && !($site->git_provider === 'github' && $inactiveBranches->isNotEmpty());
                    $sourceOptions = $envs
                        ->sortBy(fn($env) => sprintf('%02d-%s', ['production' => 0, 'development' => 1, 'preview' => 2][$env->type] ?? 9, $env->name))
                        ->values();
                @endphp
                <x-card title="Environment tree" subtitle="Production is the root. Test and preview environments branch from their parent.">
                    <x-slot:actions>
                        <span class="text-xs text-slate-500 tabular-nums">{{ $allNonProd->count() }}/{{ $nonProdMax }} test slots</span>
                    </x-slot:actions>

                    <div class="space-y-3">
                        @foreach ($treeRoots as $rootEnv)
                            @include('sites._env_tree_node', [
                                'env' => $rootEnv,
                                'site' => $site,
                                'childrenByParentId' => $childrenByParentId,
                                'depth' => 0,
                                'visited' => [],
                                'isLast' => $loop->last,
                                'inactiveBranches' => $inactiveBranches,
                                'canAddEnv' => $canAddEnv,
                                'devEnv' => $devEnv,
                                'sourceOptions' => $sourceOptions,
                            ])
                        @endforeach

                        @if ($showCreateFirstTest)
                            <div class="relative pl-7">
                                <span class="absolute left-0 top-0 h-7 w-px bg-slate-200"></span>
                                <span class="absolute left-0 top-7 h-px w-5 bg-slate-200"></span>
                                <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}">
                                    @csrf
                                    <div class="rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-4">
                                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                            <div>
                                                <p class="text-sm font-semibold text-slate-900">Create a test branch from production</p>
                                                <p class="mt-1 text-xs text-slate-500">Use develop or previews to verify changes before promoting them back to
                                                    main.</p>
                                            </div>
                                            <x-button variant="primary" size="sm" icon="lucide:plus">Create environment</x-button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        @endif
                    </div>

                    @if ($allNonProd->isNotEmpty())
                        @if ($canAddEnv)
                            <details class="mt-4 border-t border-slate-100 pt-4 group">
                                <summary
                                    class="cursor-pointer inline-flex items-center gap-1 px-3 py-2 text-sm text-purple-700 hover:text-purple-900 font-medium rounded-lg hover:bg-purple-50 focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                                    <iconify-icon icon="lucide:plus-circle"></iconify-icon>
                                    Add environment
                                </summary>
                                @if (!$devEnv)
                                    {{-- No staging yet — create the develop env --}}
                                    <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}" class="mt-3">
                                        @csrf
                                        <x-button variant="primary" size="sm" icon="lucide:flask-conical">Create staging environment</x-button>
                                    </form>
                                @else
                                    {{-- Staging exists — create a preview from a branch --}}
                                    <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}" class="mt-3 space-y-2">
                                        @csrf
                                        <div class="grid sm:grid-cols-2 gap-2">
                                            <label class="block">
                                                <span class="sr-only">Branch</span>
                                                <input type="text" name="branch" placeholder="feature/my-branch" required
                                                    list="lifna-branches-{{ $site->slug }}"
                                                    class="rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm w-full">
                                            </label>
                                            @if (!empty($branches))
                                                <datalist id="lifna-branches-{{ $site->slug }}">
                                                    @foreach ($branches as $branch)
                                                        <option value="{{ $branch }}"></option>
                                                    @endforeach
                                                </datalist>
                                            @endif
                                            <label class="block">
                                                <span class="sr-only">Source environment</span>
                                                <select name="source"
                                                    class="rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm w-full">
                                                    @foreach ($sourceOptions as $sourceEnv)
                                                        <option value="{{ $sourceEnv->slug }}">from {{ $sourceEnv->name }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                        </div>
                                        <x-button variant="primary" size="sm">Add</x-button>
                                    </form>
                                @endif
                            </details>
                        @else
                            <p class="mt-4 pt-4 border-t border-slate-100 text-xs text-slate-500">
                                <iconify-icon icon="lucide:info" class="text-sm align-text-bottom"></iconify-icon>
                                Limit reached ({{ $nonProdMax }}). Delete an environment to free a slot.
                            </p>
                        @endif
                    @endif
                </x-card>
            @endif

            {{-- Activity --}}
            <x-activity-feed :actions="$recentActions" :excludeActionId="$activeAction?->id" />
        </div>

        {{-- Right: plan, essentials, and low-frequency controls --}}
        <aside class="space-y-5">
            @if ($site->isFree())
                <x-card class="border-purple-200 bg-purple-50" :title="$planCardTitle" :subtitle="$planCardSubtitle">
                    <div class="space-y-4">
                        <div class="rounded-2xl border border-purple-100 bg-white/80 p-4">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="text-2xl font-bold text-slate-950">{{ $planPriceLabel }}</p>
                                    @if ($planPriceQualifier)
                                        <p class="mt-0.5 text-sm font-semibold text-slate-700">{{ $planPriceQualifier }}</p>
                                    @endif
                                    <p class="mt-1 text-xs text-slate-500">No long-term commitment.</p>
                                </div>
                                <x-badge tone="purple">{{ $planBadgeLabel }}</x-badge>
                            </div>
                            <p class="mt-3 text-sm leading-6 text-slate-700">{{ $planFeatureCopy }}</p>
                        </div>
                        <button type="button" onclick="window.openConfirmModal('plan-modal-{{ $site->slug }}')"
                            class="inline-flex w-full items-center justify-center gap-2 rounded-2xl bg-purple-700 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-purple-900/15 hover:bg-purple-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-700">
                            <iconify-icon icon="lucide:sparkles" class="text-base"></iconify-icon>
                            Activate Live plan
                        </button>
                    </div>
                </x-card>
            @elseif (!$site->isBillingExempt())
                <x-card title="Plan">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-900">Live site plan</p>
                            <p class="mt-1 text-sm text-slate-500">
                                {{ $monthlyPriceLabel }} · billing active
                            </p>
                        </div>
                        <x-badge tone="success" icon="lucide:check">Active</x-badge>
                    </div>
                </x-card>
            @endif

            <x-card title="Essentials">
                <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                    <div>
                        <dt class="text-xs text-slate-500">PHP</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $site->php_version }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Database</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">MariaDB</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Redis</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $site->redis_enabled ? 'Enabled' : 'Off' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Email</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $emailStatus }}</dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-xs text-slate-500">Custom domains</dt>
                        @if ($siteDomains->isNotEmpty())
                            <dd class="mt-1 space-y-1.5">
                                @foreach ($siteDomains->take(3) as $domain)
                                    @php
                                        $dnsTone =
                                            ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][
                                                $domain->domain_status
                                            ] ?? 'neutral';
                                        $sslTone =
                                            ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$domain->ssl_status] ??
                                            'neutral';
                                    @endphp
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <code class="max-w-full truncate rounded bg-slate-100 px-2 py-1 text-xs text-slate-700">{{ $domain->domain }}</code>
                                        @if ($domain->is_primary)
                                            <x-badge tone="info">Default</x-badge>
                                        @endif
                                        <x-badge :tone="$dnsTone">DNS {{ ucfirst($domain->domain_status) }}</x-badge>
                                        <x-badge :tone="$sslTone">SSL {{ ucfirst($domain->ssl_status) }}</x-badge>
                                    </div>
                                @endforeach
                                @if ($siteDomains->count() > 3)
                                    <p class="text-xs text-slate-500">+{{ $siteDomains->count() - 3 }} more</p>
                                @endif
                            </dd>
                        @else
                            <dd class="mt-0.5 font-medium text-slate-900">{{ $site->isFree() ? 'Available on Live' : 'Not set' }}</dd>
                        @endif
                    </div>
                    <div class="col-span-2">
                        <dt class="text-xs text-slate-500">Site updates</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $site->auto_security_updates ? $updatePolicyLabel : 'Off' }}</dd>
                    </div>
                </dl>

                @if ($siteDomains->isNotEmpty())
                    <details class="mt-4 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        <summary class="cursor-pointer text-xs font-semibold text-slate-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded">
                            Domain setup
                        </summary>
                        <div class="mt-3 rounded-lg border border-slate-200 bg-white p-3 text-xs text-slate-600">
                            <p>Create this DNS record with your domain provider for each domain. For a root domain like example.com, use ALIAS, ANAME, or CNAME
                                flattening to the same target.</p>
                            <code class="mt-2 block rounded bg-slate-50 p-2 font-mono text-[11px] text-slate-700 break-all">CNAME your-domain.com ->
                                {{ $customDomainTarget }}</code>
                        </div>
                        <div class="mt-3 space-y-2">
                            @foreach ($siteDomains as $domain)
                                @php
                                    $dnsTone =
                                        ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$domain->domain_status] ??
                                        'neutral';
                                    $sslTone =
                                        ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$domain->ssl_status] ??
                                        'neutral';
                                @endphp
                                <div class="rounded-lg border border-slate-200 bg-white p-3">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <code class="max-w-full truncate rounded bg-slate-100 px-2 py-1 text-xs text-slate-700">{{ $domain->domain }}</code>
                                        @if ($domain->is_primary)
                                            <x-badge tone="info">Default</x-badge>
                                        @endif
                                        <x-badge :tone="$dnsTone">DNS {{ ucfirst($domain->domain_status) }}</x-badge>
                                        <x-badge :tone="$sslTone">SSL {{ ucfirst($domain->ssl_status) }}</x-badge>
                                    </div>
                                    @if ($domain->check_error)
                                        <p class="mt-2 text-xs text-red-600">{{ $domain->check_error }}</p>
                                    @endif
                                    @if ($domain->last_checked_at)
                                        <p class="mt-2 text-xs text-slate-400">Last checked {{ $domain->last_checked_at->diffForHumans() }}</p>
                                    @endif
                                    @if ($domain->id)
                                        <div class="mt-2 flex flex-wrap gap-2">
                                            <form method="POST" action="{{ route('sites.domains.verify', [$site->slug, $domain->id]) }}">
                                                @csrf
                                                <x-button variant="ghost" size="sm">Verify now</x-button>
                                            </form>
                                            @if ($domain->verified && !$domain->is_primary)
                                                <form method="POST" action="{{ route('sites.domains.primary', [$site->slug, $domain->id]) }}">
                                                    @csrf
                                                    <x-button variant="ghost" size="sm">Make default</x-button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('sites.domains.remove', [$site->slug, $domain->id]) }}">
                                                @csrf
                                                @method('DELETE')
                                                <x-button variant="ghost" size="sm">Remove</x-button>
                                            </form>
                                        </div>
                                    @else
                                        <form method="POST" action="{{ route('sites.domain.verify', $site->slug) }}" class="mt-2">
                                            @csrf
                                            <x-button variant="ghost" size="sm">Verify now</x-button>
                                        </form>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="mt-3 space-y-2">
                            @csrf
                            <input type="text" name="custom_domain" placeholder="another.example.com" required
                                class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            <x-button variant="primary" size="sm" class="w-full">Add another domain</x-button>
                        </form>
                    </details>
                @elseif (!$site->isFree())
                    <details class="mt-4 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        <summary class="cursor-pointer text-xs font-semibold text-slate-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded">
                            Add custom domain
                        </summary>
                        <div class="mt-3 rounded-lg border border-slate-200 bg-white p-3 text-xs text-slate-600">
                            <p>Use a CNAME for www or another subdomain, then verify it here once DNS has propagated.</p>
                            <code class="mt-2 block rounded bg-slate-50 p-2 font-mono text-[11px] text-slate-700 break-all">www.example.com ->
                                {{ $customDomainTarget }}</code>
                            <p class="mt-2">For a root domain like example.com, use ALIAS, ANAME, or CNAME flattening to the same target.</p>
                        </div>
                        <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="mt-3 space-y-2">
                            @csrf
                            <input type="text" name="custom_domain" placeholder="www.example.com" required
                                class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            <x-button variant="primary" size="sm" class="w-full">Add domain</x-button>
                        </form>
                    </details>
                @endif

                <div class="mt-4 grid grid-cols-2 gap-2 border-t border-slate-100 pt-4">
                    <a href="{{ route('sites.settings', $site->slug) }}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-purple-50 hover:text-purple-800">
                        <iconify-icon icon="lucide:settings"></iconify-icon>
                        Settings
                    </a>
                    <a href="{{ route('sites.env-vars', $site->slug) }}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-purple-50 hover:text-purple-800">
                        <iconify-icon icon="lucide:key-round"></iconify-icon>
                        Variables
                        @if ($projectVarCount > 0)
                            <span class="rounded-full bg-purple-100 px-1.5 py-0.5 text-[10px] text-purple-800">{{ $projectVarCount }}</span>
                        @endif
                    </a>
                </div>
            </x-card>

            {{-- Storage — measured lazily by UsageService; manual Refresh stays
                 as a no-reload override for users who want an immediate recheck. --}}
            <x-card data-storage-card data-refresh-url="{{ route('sites.storage.refresh', $site->slug) }}">
                <x-slot:title>Storage</x-slot:title>
                <x-slot:actions>
                    <button type="button" data-storage-refresh title="Re-measure disk usage"
                        class="text-xs text-purple-700 hover:text-purple-900 font-medium inline-flex items-center gap-1 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded px-1 disabled:opacity-50 disabled:cursor-not-allowed">
                        <iconify-icon data-storage-refresh-icon icon="lucide:refresh-cw" class="text-xs"></iconify-icon>
                        <span data-storage-refresh-label>Refresh</span>
                    </button>
                </x-slot:actions>
                <div data-storage-body>
                    @include('sites._storage_card_body', ['site' => $site, 'storage' => $storage])
                </div>
                <form method="POST" action="{{ route('sites.storage.buy', $site->slug) }}" class="mt-3">
                    @csrf
                    <input type="hidden" name="blocks" value="1">
                    <x-button variant="primary" size="sm" class="w-full">Add 10 GB
                        (£{{ number_format(config('lifna.storage.block_price_pence') / 100, 2) }}/mo)</x-button>
                </form>
                @if ($site->storage_addon_blocks > 0)
                    <form method="POST" action="{{ route('sites.storage.remove', $site->slug) }}" class="mt-2"
                        onsubmit="return confirm('Remove a 10 GB storage addon block?')">
                        @csrf
                        <input type="hidden" name="blocks" value="1">
                        <button type="submit" class="text-xs text-slate-500 hover:text-slate-900 w-full text-center">Remove a block</button>
                    </form>
                @endif
            </x-card>
            @once
                <script>
                    (function() {
                        // Refresh the storage card when the button is clicked.
                        // Server-renders the inner HTML so colour
                        // thresholds, segment widths, and warning blocks stay owned by
                        // Blade — JS just swaps innerHTML.
                        const card = document.querySelector('[data-storage-card]');
                        if (!card) return;
                        const url = card.dataset.refreshUrl;
                        const body = card.querySelector('[data-storage-body]');
                        const button = card.querySelector('[data-storage-refresh]');
                        const icon = card.querySelector('[data-storage-refresh-icon]');
                        const label = card.querySelector('[data-storage-refresh-label]');
                        const csrf = document.querySelector('meta[name="csrf-token"]')?.content;

                        async function refresh(silent = false) {
                            if (!silent && button) {
                                button.disabled = true;
                                if (icon) icon.classList.add('animate-spin');
                                if (label) label.textContent = 'Refreshing…';
                            }
                            try {
                                const r = await fetch(url, {
                                    method: 'POST',
                                    headers: {
                                        'Accept': 'application/json',
                                        'X-CSRF-TOKEN': csrf,
                                        'X-Requested-With': 'XMLHttpRequest',
                                    },
                                });
                                if (!r.ok) return;
                                const data = await r.json();
                                if (data.html && body) body.innerHTML = data.html;
                            } catch (e) {
                                // Silent failure — the cached value stays visible. The user
                                // can hit Refresh manually to retry.
                            } finally {
                                if (!silent && button) {
                                    button.disabled = false;
                                    if (icon) icon.classList.remove('animate-spin');
                                    if (label) label.textContent = 'Refresh';
                                }
                            }
                        }

                        if (button) button.addEventListener('click', () => refresh(false));
                    })
                    ();
                </script>
            @endonce

            {{-- Plan activation modal (used by the plan and launch CTAs) --}}
            @if ($site->isFree())
                <x-confirm-modal id="plan-modal-{{ $site->slug }}" title="Activate your Live site plan"
                    message="Unlock MariaDB, custom domains, and all production features." :confirmLabel="'Activate — ' . $monthlyPriceLabel" confirmTone="primary" cancelLabel="Maybe later"
                    :action="route('sites.billing.activate', $site->slug)">
                    <x-slot:extra>
                        <ul class="space-y-1.5 text-sm text-slate-700">
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                                MariaDB database</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                                Custom domain + SSL</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                                20,000 visits/month</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                                5 GB storage</li>
                        </ul>
                    </x-slot:extra>
                </x-confirm-modal>
            @endif

            {{-- Danger zone --}}
            <x-card title="Danger zone" tone="danger">
                <form method="POST" action="{{ route('sites.destroy', $site->slug) }}"
                    onsubmit="return confirm('Delete this site? This immediately removes the container, volume, and database record. This cannot be undone.')">
                    @csrf @method('DELETE')
                    <x-button variant="danger" size="sm" icon="lucide:trash-2" class="w-full">Delete this site</x-button>
                </form>
            </x-card>
        </aside>
    </div>

    @include('components.action-log-modal')
</x-app-layout>
