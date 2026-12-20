@php
    $activeAction = $site
        ->actions()
        ->whereIn('status', ['pending', 'running'])
        ->latest('id')
        ->first();
    $hasActiveAction = (bool) $activeAction;
    $deployCount = $site->deployments()->count();
    $envs = $site->environments->load('pendingDeployments');
    $prodEnv = $envs->firstWhere('type', 'production');
    $prodPendingDeploys = $prodEnv?->pendingDeployments ?? collect();
    $devEnv = $envs->firstWhere('type', 'development');
    $previews = $envs->where('type', 'preview')->sortBy('name')->values();
    $pilotUpdateEnvs = $envs->where('type', 'update')->sortBy('name')->values();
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
    $basePricePence = config()->integer('lifna.base_price_pence');
    $billingDeal ??= null;
    $dealDiscountPence = $billingDeal && !$billingDeal->isFree() ? $billingDeal->discountPence($basePricePence) : 0;
    $poundsLabel = fn(int $pence): string => '£' . ($pence % 100 === 0 ? number_format($pence / 100, 0) : number_format($pence / 100, 2));
    $monthlyPriceLabel = $poundsLabel($basePricePence - $dealDiscountPence) . '/mo';
    $standardPriceLabel = $poundsLabel($basePricePence) . '/mo';
    $projectVarCount = count($site->getEnvVarsDecrypted());
    $statusTone = match ($site->status) {
        'active' => 'success',
        'provisioning' => 'info',
        'failed' => 'danger',
        'billing_required' => 'warning',
        default => 'neutral',
    };
    $emailStatus = !$site->email_sending_enabled ? 'Disabled' : ($site->email_use_platform_relay ? 'Lifna relay' : 'Custom SMTP');
    $isFreeTrial = $site->isFree() && $site->isInTrialPeriod();
    $trialDays = max(1, (int) config('lifna.free_trial_days'));
    $trialEndsAt = $site->trial_ends_at ?? $site->created_at?->copy()->addDays($trialDays);
    $trialDaysLeft = $trialEndsAt ? max(0, (int) ceil(now()->diffInDays($trialEndsAt, false))) : 0;
    $trialProgress = (int) round(min(100, max(0, (($trialDays - $trialDaysLeft) / $trialDays) * 100)));
    $planCardTitle = $isFreeTrial ? 'Live trial' : 'Activate Live';
    $planCardSubtitle = $isFreeTrial
        ? 'Switch to Live when this site is ready for production traffic.'
        : 'Unlock the production features this site needs before launch.';
    $planPriceLabel = $monthlyPriceLabel;
    $planPriceQualifier = $isFreeTrial ? 'after trial' : null;
    $planFeatures = ['Custom domains', 'Free SSL certificates', 'Paid add-ons', 'Production limits'];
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
    $limitLabels = collect($usageLimitDetails)->pluck('label');
    $canBuyAddons = auth()->user()?->can('update', $site) ?? false;
    $bannerAddons = collect([
        'storage' => $limitLabels->contains('Storage') ? 'Add ' . number_format(config()->integer('lifna.storage.block_mb') / 1024) . ' GB' : null,
        'visitors' => $limitLabels->contains('Visitors') ? 'Add ' . number_format(config()->integer('lifna.visitors.block_size')) . ' visitors' : null,
    ])->filter();
    $usagePlanUrl = route('sites.usage', $site->slug) . '#plan';
@endphp
<x-app-layout :title="$site->name" :currentSite="$site" :topChrome="false">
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
                    class="text-accent-fg hover:underline inline-flex items-center gap-1">
                    {{ $site->default_domain_url }} <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
                </a>
            @else
                <a href="{{ $site->default_domain_url }}" target="_blank" class="text-accent-fg hover:underline inline-flex items-center gap-1">
                    {{ $site->default_domain_url }} <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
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

    <x-lifna::health-summary class="mb-6" title="Site status" :items="app(\App\Services\SiteStatusSummary::class)->for($site)" attentionLabel=":count need attention" data-site-status />

    {{-- "What's next?" panel for first-time / unconfigured sites --}}
    @if ($deployCount === 0 && $site->status === 'active' && !$prodEnv?->drupal_installed_at)
        <x-card padding="px-5 py-4" class="mb-5 border-accent-line bg-accent-soft">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-start gap-3">
                    <div class="w-10 h-10 rounded-xl bg-accent-solid flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:sparkles" class="text-white text-xl"></iconify-icon>
                    </div>
                    <div>
                        <p class="font-semibold text-fg">Finish the Drupal installer first.</p>
                        <p class="mt-1 text-sm text-fg-muted">After the site is installed, add a test environment and configure production settings.</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($prodEnv)
                        <form method="POST" action="{{ route('environments.restart-installer', [$site->slug, $prodEnv->slug]) }}"
                            onsubmit="return confirm('Start the Drupal installer over? Anything the installer has already set up is removed.')">
                            @csrf
                            <x-button type="submit" variant="secondary" icon="lucide:rotate-ccw"
                                title="Use this if the installer says it can only be continued in the browser session that started it">Start installer
                                over</x-button>
                        </form>
                    @endif
                    <x-button variant="primary" icon="lucide:external-link" :href="$prodEnv ? route('environments.open', [$site->slug, $prodEnv->slug]) : $site->main_url" target="_blank" rel="noopener">Open installer</x-button>
                </div>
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
                <iconify-icon icon="lucide:credit-card" class="text-xl text-warning-fg flex-shrink-0"></iconify-icon>
                <span class="flex-1 text-sm text-fg">{{ $bannerCopy[0] }}</span>
                <a href="{{ route('workspace.billing') }}" class="text-sm font-medium underline whitespace-nowrap">Update billing</a>
            </div>
        </x-card>
    @elseif($site->billing_status === 'billing_required')
        <x-card tone="warning" padding="px-5 py-4" class="mb-5">
            <div class="flex items-center gap-3">
                <iconify-icon icon="lucide:alert-triangle" class="text-xl text-warning-fg flex-shrink-0"></iconify-icon>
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
                    <iconify-icon icon="lucide:alert-triangle" class="mt-0.5 text-lg text-danger-fg flex-shrink-0"></iconify-icon>
                    <div>
                        <p class="text-sm font-medium text-danger-fg">This site has exceeded its usage limits.</p>
                        <p class="mt-1 text-sm text-danger-fg">
                            {{ $usageLimitSummary !== '' ? $usageLimitSummary . '.' : 'Open the usage page to review the current monthly usage.' }}
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-3 text-sm sm:justify-end">
                    @if ($canBuyAddons)
                        @foreach ($bannerAddons as $addon => $label)
                            <form method="POST" action="{{ route('sites.addon-blocks.add', [$site->slug, $addon]) }}">
                                @csrf
                                <button type="submit" class="font-medium text-danger-fg underline whitespace-nowrap">{{ $label }}</button>
                            </form>
                        @endforeach
                    @endif
                    <a href="{{ $usagePlanUrl }}" class="font-medium text-danger-fg underline whitespace-nowrap">View usage</a>
                    <a href="{{ route('support.create', ['type' => 'billing_issue', 'site_id' => $site->id]) }}"
                        class="font-medium text-danger-fg underline whitespace-nowrap">Contact support</a>
                </div>
            </div>
        </x-card>
    @elseif($currentUsage?->hasAnyWarning())
        <x-card tone="warning" padding="px-5 py-4" class="mb-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="flex items-start gap-3">
                    <iconify-icon icon="lucide:alert-circle" class="mt-0.5 text-lg text-warning-fg flex-shrink-0"></iconify-icon>
                    <div>
                        <p class="text-sm font-medium text-warning-fg">This site is approaching its usage limits.</p>
                        <p class="mt-1 text-sm text-warning-fg">
                            {{ $usageLimitSummary !== '' ? $usageLimitSummary . '.' : 'Open the usage page to review the current monthly usage.' }}
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-3 text-sm sm:justify-end">
                    @if ($canBuyAddons)
                        @foreach ($bannerAddons as $addon => $label)
                            <form method="POST" action="{{ route('sites.addon-blocks.add', [$site->slug, $addon]) }}">
                                @csrf
                                <button type="submit" class="font-medium text-warning-fg underline whitespace-nowrap">{{ $label }}</button>
                            </form>
                        @endforeach
                    @endif
                    <a href="{{ $usagePlanUrl }}" class="font-medium text-warning-fg underline whitespace-nowrap">View usage</a>
                </div>
            </div>
        </x-card>
    @endif

    {{-- Live action strip — visible during provisioning, deploys, syncs, etc.
         "Deploy now" drops its progress card into this slot. --}}
    <div data-live-action-slot @class(['mb-5' => $hasActiveAction])>
        @if ($hasActiveAction)
            <x-live-action-strip :action="$activeAction" :site="$site" />
        @endif
    </div>

    {{-- One release point: Pilot deploys its own update environments, and other test
         environments only get a badge on their card. --}}
    @if ($prodEnv && $prodPendingDeploys->isNotEmpty())
        <div class="mb-5" data-site-pending-deploy>
            @include('environments.partials.deployment-queue', [
                'site' => $site,
                'env' => $prodEnv,
                'queued' => $prodPendingDeploys,
                'deployInProgress' => $prodEnv->status === 'deploying',
            ])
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
                    $customerTestEnvs = collect([$devEnv])
                        ->filter()
                        ->merge($previews);
                    $allNonProd = $customerTestEnvs->merge($pilotUpdateEnvs);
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
                        ->whereIn('type', ['production', 'development', 'preview'])
                        ->sortBy(fn($env) => sprintf('%02d-%s', ['production' => 0, 'development' => 1, 'preview' => 2][$env->type] ?? 9, $env->name))
                        ->values();
                @endphp
                <x-card title="Environment tree" subtitle="Production is the root. Test and preview environments branch from their parent.">
                    <x-slot:actions>
                        <span class="text-xs text-fg-muted tabular-nums">{{ $customerTestEnvs->count() }}/{{ $nonProdMax }} test slots</span>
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
                                <span class="absolute left-0 top-0 h-7 w-px bg-subtle-active"></span>
                                <span class="absolute left-0 top-7 h-px w-5 bg-subtle-active"></span>
                                <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}">
                                    @csrf
                                    <div class="rounded-xl border border-dashed border-line-control bg-subtle px-4 py-4">
                                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                            <div>
                                                <p class="text-sm font-semibold text-fg">Create a test branch from production</p>
                                                <p class="mt-1 text-xs text-fg-muted">Use develop or previews to verify changes before promoting them back to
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
                            <details class="mt-4 border-t border-line pt-4 group">
                                <summary
                                    class="cursor-pointer inline-flex items-center gap-1 px-3 py-2 text-sm text-accent-fg hover:text-accent-fg font-medium rounded-lg hover:bg-accent-soft focus:outline-none focus:ring-2 focus:ring-accent/30">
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
                                                    class="rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm w-full">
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
                                                    class="rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm w-full">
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
                            <p class="mt-4 pt-4 border-t border-line text-xs text-fg-muted">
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
                <section class="overflow-hidden rounded-xl border border-line bg-surface shadow-sm" data-plan-card>
                    <div class="p-5">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="text-base font-semibold text-fg">{{ $planCardTitle }}</h3>
                            @if ($isFreeTrial)
                                <span
                                    class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full bg-accent-soft px-2.5 py-0.5 text-xs font-semibold text-accent-fg ring-1 ring-inset ring-accent-line">
                                    <iconify-icon icon="lucide:clock" class="text-sm"></iconify-icon>
                                    {{ $trialDaysLeft }} {{ \Illuminate\Support\Str::plural('day', $trialDaysLeft) }} left
                                </span>
                            @else
                                <span
                                    class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full bg-warning-soft px-2.5 py-0.5 text-xs font-semibold text-warning-fg ring-1 ring-inset ring-warning-line">
                                    Trial ended
                                </span>
                            @endif
                        </div>
                        <p class="mt-1 text-sm leading-5 text-fg-muted">{{ $planCardSubtitle }}</p>

                        @if ($isFreeTrial && $trialEndsAt)
                            <div class="mt-4">
                                <div class="h-1.5 overflow-hidden rounded-full bg-subtle" role="progressbar" aria-label="Trial used" aria-valuemin="0"
                                    aria-valuemax="100" aria-valuenow="{{ $trialProgress }}">
                                    <div class="h-full rounded-full bg-accent-solid" style="width: {{ $trialProgress }}%"></div>
                                </div>
                                <p class="mt-1.5 text-xs text-fg-muted">Trial ends {{ $trialEndsAt->format('j M Y') }}</p>
                            </div>
                        @endif

                        <div class="mt-5 flex items-baseline gap-1.5">
                            <span class="text-3xl font-extrabold tracking-tight text-fg">{{ $planPriceLabel }}</span>
                            @if ($dealDiscountPence > 0)
                                <span class="text-sm font-medium text-fg-subtle line-through">{{ $standardPriceLabel }}</span>
                            @endif
                            @if ($planPriceQualifier)
                                <span class="text-sm font-medium text-fg-muted">{{ $planPriceQualifier }}</span>
                            @endif
                        </div>
                        @if ($dealDiscountPence > 0)
                            <p class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-accent-fg" data-plan-deal>
                                <iconify-icon icon="lucide:badge-percent" class="text-sm"></iconify-icon>
                                {{ $billingDeal->label() }} · {{ $billingDeal->ends_at ? 'until ' . $billingDeal->ends_at->format('j M Y') : 'no end date' }}
                            </p>
                        @endif
                        <p class="mt-0.5 text-xs text-fg-muted">Per site. Cancel anytime.</p>

                        <ul class="mt-4 space-y-2 text-sm text-fg-muted">
                            @foreach ($planFeatures as $feature)
                                <li class="flex items-center gap-2">
                                    <iconify-icon icon="lucide:check" class="shrink-0 text-base text-success-fg"></iconify-icon>
                                    {{ $feature }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                    <div class="border-t border-line bg-subtle/60 px-5 py-4">
                        <button type="button" onclick="window.openConfirmModal('plan-modal-{{ $site->slug }}')"
                            class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-accent-solid px-4 py-2.5 text-sm font-semibold text-accent-on shadow-sm shadow-purple-900/15 hover:bg-accent-solid-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent">
                            <iconify-icon icon="lucide:sparkles" class="text-base"></iconify-icon>
                            Activate Live plan
                        </button>
                    </div>
                </section>
            @elseif ($site->isServerBilled())
                <x-card title="Plan">
                    <div class="flex items-start justify-between gap-3" data-server-plan-card>
                        <div>
                            <p class="text-sm font-semibold text-fg">Included with your server</p>
                            <p class="mt-1 text-sm text-fg-muted">
                                No per-site charge{{ $site->server ? ' on ' . $site->server->name : '' }}. Custom domains and production limits are on.
                            </p>
                        </div>
                        <x-badge tone="success" icon="lucide:server">Server plan</x-badge>
                    </div>
                </x-card>
            @elseif ($site->isBillingExempt())
                <x-card title="Plan" data-plan-free>
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-fg">Free plan</p>
                            <p class="mt-1 text-sm text-fg-muted">
                                All Live features, courtesy of Lifna.
                                @if ($billingDeal?->ends_at)
                                    Free until {{ $billingDeal->ends_at->format('j M Y') }}, then {{ $standardPriceLabel }}.
                                @endif
                            </p>
                        </div>
                        <x-badge tone="success" icon="lucide:gift">Free</x-badge>
                    </div>
                </x-card>
            @else
                <x-card title="Plan">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-fg">Live site plan</p>
                            <p class="mt-1 text-sm text-fg-muted">
                                {{ $monthlyPriceLabel }}
                                @if ($dealDiscountPence > 0)
                                    <span class="text-fg-subtle line-through">{{ $standardPriceLabel }}</span>
                                @endif
                                · billing active
                            </p>
                            @if ($dealDiscountPence > 0)
                                <p class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-accent-fg" data-plan-deal>
                                    <iconify-icon icon="lucide:badge-percent" class="text-sm"></iconify-icon>
                                    {{ $billingDeal->label() }} ·
                                    {{ $billingDeal->ends_at ? 'until ' . $billingDeal->ends_at->format('j M Y') : 'no end date' }}
                                </p>
                            @endif
                        </div>
                        <x-badge tone="success" icon="lucide:check">Active</x-badge>
                    </div>
                </x-card>
            @endif

            <x-card title="Essentials">
                <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                    <div>
                        <dt class="text-xs text-fg-muted">PHP</dt>
                        <dd class="mt-0.5 font-medium text-fg">{{ $site->php_version }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-fg-muted">Database</dt>
                        <dd class="mt-0.5 font-medium text-fg">MariaDB</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-fg-muted">Redis</dt>
                        <dd class="mt-0.5 font-medium text-fg">{{ $site->redis_enabled ? 'Enabled' : 'Off' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-fg-muted">Meilisearch</dt>
                        <dd class="mt-0.5 font-medium text-fg">{{ $site->meilisearch_enabled ? 'Enabled' : 'Off' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-fg-muted">RabbitMQ</dt>
                        <dd class="mt-0.5 font-medium text-fg">{{ $site->rabbitmq_enabled ? 'Enabled' : 'Off' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-fg-muted">Email</dt>
                        <dd class="mt-0.5 font-medium text-fg">{{ $emailStatus }}</dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-xs text-fg-muted">Custom domains</dt>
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
                                        <code class="max-w-full truncate rounded bg-subtle px-2 py-1 text-xs text-fg-muted">{{ $domain->domain }}</code>
                                        @if ($domain->is_primary)
                                            <x-badge tone="info">Default</x-badge>
                                        @endif
                                        <x-badge :tone="$dnsTone">DNS {{ ucfirst($domain->domain_status) }}</x-badge>
                                        <x-badge :tone="$sslTone">SSL {{ ucfirst($domain->ssl_status) }}</x-badge>
                                    </div>
                                @endforeach
                                @if ($siteDomains->count() > 3)
                                    <p class="text-xs text-fg-muted">+{{ $siteDomains->count() - 3 }} more</p>
                                @endif
                            </dd>
                        @else
                            <dd class="mt-0.5 font-medium text-fg">{{ $site->isFree() ? 'Available on Live' : 'Not set' }}</dd>
                        @endif
                    </div>
                    <div class="col-span-2">
                        <dt class="text-xs text-fg-muted">Security updates</dt>
                        <dd class="mt-0.5 font-medium text-fg">{{ $site->pilot_security_updates_enabled ? 'Enabled' : 'Off' }}</dd>
                    </div>
                </dl>

                <div class="mt-4 rounded-xl border border-line bg-subtle px-3 py-3">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-fg-muted">Domains</p>
                            @if ($siteDomains->isNotEmpty())
                                <p class="mt-1 text-xs text-fg-muted">
                                    {{ $siteDomains->where('verified', true)->count() }} verified of {{ $siteDomains->count() }}
                                </p>
                            @else
                                <p class="mt-1 text-xs text-fg-muted">{{ $site->isFree() ? 'Available on Live' : 'Not configured' }}</p>
                            @endif
                        </div>
                        <a href="{{ route('sites.settings', $site->slug) }}#domains"
                            class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-line bg-surface px-3 py-2 text-xs font-semibold text-fg-muted hover:bg-accent-soft hover:text-accent-fg">
                            <iconify-icon icon="lucide:globe"></iconify-icon>
                            Manage
                        </a>
                    </div>
                    @if ($primaryDomain?->check_error)
                        <p class="mt-2 text-xs text-danger-fg">{{ $primaryDomain->check_error }}</p>
                    @elseif ($primaryDomain?->last_checked_at)
                        <p class="mt-2 text-xs text-fg-subtle">Last checked {{ $primaryDomain->last_checked_at->diffForHumans() }}</p>
                    @endif
                </div>

                <div class="mt-4 grid grid-cols-2 gap-2 border-t border-line pt-4">
                    <a href="{{ route('sites.settings', $site->slug) }}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-line bg-surface px-3 py-2 text-xs font-semibold text-fg-muted hover:bg-accent-soft hover:text-accent-fg">
                        <iconify-icon icon="lucide:settings"></iconify-icon>
                        Settings
                    </a>
                    <a href="{{ route('sites.settings', $site->slug) . '#variables' }}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-line bg-surface px-3 py-2 text-xs font-semibold text-fg-muted hover:bg-accent-soft hover:text-accent-fg">
                        <iconify-icon icon="lucide:key-round"></iconify-icon>
                        Variables
                        @if ($projectVarCount > 0)
                            <span class="rounded-full bg-accent-soft px-1.5 py-0.5 text-[10px] text-accent-fg">{{ $projectVarCount }}</span>
                        @endif
                    </a>
                </div>
            </x-card>

            @if (($podHosting ?? null) !== null)
                @include('sites._pod_hosting', ['podHosting' => $podHosting])
            @endif

            {{-- Storage — measured lazily by UsageService; manual Refresh stays
                 as a no-reload override for users who want an immediate recheck. --}}
            <x-card data-storage-card data-refresh-url="{{ route('sites.storage.refresh', $site->slug) }}">
                <x-slot:title>Storage</x-slot:title>
                <x-slot:actions>
                    <button type="button" data-storage-refresh title="Re-measure disk usage"
                        class="text-xs text-accent-fg hover:text-accent-fg font-medium inline-flex items-center gap-1 focus:outline-none focus:ring-2 focus:ring-accent/30 rounded px-1 disabled:opacity-50 disabled:cursor-not-allowed">
                        <iconify-icon data-storage-refresh-icon icon="lucide:refresh-cw" class="text-xs"></iconify-icon>
                        <span data-storage-refresh-label>Refresh</span>
                    </button>
                </x-slot:actions>
                <div data-storage-body>
                    @include('sites._storage_card_body', ['site' => $site, 'storage' => $storage])
                </div>
                <a href="{{ $usagePlanUrl }}"
                    class="mt-3 inline-flex w-full items-center justify-center gap-1.5 rounded-xl border border-line bg-surface px-3 py-2 text-xs font-semibold text-fg-muted hover:bg-accent-soft hover:text-accent-fg">
                    <iconify-icon icon="lucide:gauge"></iconify-icon>
                    Plan limits &amp; storage add-ons
                </a>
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
                    message="Custom domains, production limits and paid add-ons for this site. Billing starts today and ends your free trial."
                    :confirmLabel="($needsCardToActivate ? 'Add card and activate — ' : 'Activate — ') . $monthlyPriceLabel" confirmTone="primary" cancelLabel="Maybe later" :action="route('sites.billing.activate', $site->slug)">
                    <x-slot:extra>
                        <ul class="space-y-1.5 text-sm text-fg-muted">
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-success-fg flex-shrink-0"></iconify-icon>
                                Paid add-ons such as Meilisearch and RabbitMQ</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-success-fg flex-shrink-0"></iconify-icon>
                                Custom domain + SSL</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-success-fg flex-shrink-0"></iconify-icon>
                                20,000 visits/month</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-success-fg flex-shrink-0"></iconify-icon>
                                5 GB storage</li>
                        </ul>
                        @if ($needsCardToActivate)
                            <p class="mt-3 flex items-center gap-2 text-xs text-fg-muted"><iconify-icon icon="lucide:lock"
                                    class="flex-shrink-0"></iconify-icon>
                                You'll enter your card details on Stripe's secure page next.</p>
                        @endif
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

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const actionSlot = document.querySelector('[data-live-action-slot]');
            let releasedFromBanner = false;
            // Environments, the status badge and the URL are rendered server-side, so a page
            // opened mid-provisioning still says "No environments yet" until it reloads.
            const reloadWhenProvisioned = @json($site->status === 'provisioning');

            // The banner is stale once its deploy finishes; the progress card keeps the result visible after reload.
            document.addEventListener('lifna:action-complete', () => {
                if (releasedFromBanner || reloadWhenProvisioned) window.location.reload();
            });

            document.addEventListener('submit', async event => {
                const deployForm = event.target.closest?.('[data-deploy-form]');
                if (!deployForm || !actionSlot) return;
                event.preventDefault();

                const button = deployForm.querySelector('button[type="submit"]');
                const originalContent = button?.innerHTML;
                button?.setAttribute('disabled', 'disabled');

                try {
                    const response = await fetch(deployForm.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
                        },
                    });
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Could not start the deployment.');

                    releasedFromBanner = true;
                    actionSlot.classList.add('mb-5');
                    actionSlot.innerHTML = payload.status_html;
                    document.querySelectorAll('[data-deploy-form] button[type="submit"]').forEach(other => {
                        other.setAttribute('disabled', 'disabled');
                        other.innerHTML =
                            '<iconify-icon icon="lucide:loader-2" class="text-base animate-spin"></iconify-icon> Deploying…';
                    });
                    const panel = actionSlot.querySelector('[data-live-action]');
                    panel?.scrollIntoView({
                        block: 'nearest',
                        behavior: 'smooth'
                    });
                    window.lifnaPollLiveAction?.(panel);
                } catch (error) {
                    button?.removeAttribute('disabled');
                    if (button && originalContent) button.innerHTML = originalContent;
                    window.alert(error instanceof Error ? error.message : 'Could not start the deployment.');
                }
            });
        });
    </script>
</x-app-layout>
