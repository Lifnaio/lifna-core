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
    $previewMax = (int) config('lifna.max_preview_environments');
    $recentActions = $site->actions()->with('environment', 'user')->take(15)->get();
    $storage = app(\App\Services\UsageService::class)->storageStatus($site);
    $blockMb = (int) config('lifna.storage.block_mb');
    $updatePolicyLabel =
        [
            'security' => 'Security only',
            'stable' => 'Stable releases',
            'major' => 'Major updates',
            'rc' => 'Stable releases',
        ][$site->update_policy ?? 'security'] ?? 'Security only';
    $statusTone = match ($site->status) {
        'active' => 'success',
        'provisioning' => 'info',
        'failed' => 'danger',
        'billing_required' => 'warning',
        default => 'neutral',
    };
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
            @if ($site->status === 'active' && $site->productionEnvironment)
                <x-button variant="primary" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $site->productionEnvironment->slug])" target="_blank" rel="noopener">Open
                    site</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- "What's next?" panel for first-time / unconfigured sites --}}
    @if ($deployCount === 0 && $site->status === 'active')
        <x-card padding="px-6 pb-5" class="mb-5 bg-purple-50 border-purple-200">
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-full bg-purple-700 flex items-center justify-center flex-shrink-0">
                    <iconify-icon icon="lucide:sparkles" class="text-white text-xl"></iconify-icon>
                </div>
                <div class="flex-1">
                    <p class="font-semibold text-slate-900">Your site is live — what's next?</p>
                    <ol class="mt-3 space-y-1.5 text-sm text-slate-700 list-decimal list-inside">
                        <li><a href="{{ $prodEnv ? route('environments.open', [$site->slug, $prodEnv->slug]) : $site->main_url }}" target="_blank"
                                class="font-medium text-purple-800 hover:underline">Open the installer</a> and finish the Drupal setup wizard</li>
                        <li>Add a custom domain when you're ready (free with the £25/mo tier)</li>
                        <li>Spin up a <code class="bg-white px-1 rounded">develop</code> environment so you can preview changes safely</li>
                        <li>Enable Redis cache (free) for faster page loads</li>
                    </ol>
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
    @if ($site->currentUsage?->over_limit)
        <x-card tone="danger" padding="px-5 py-4" class="mb-5">
            <p class="text-sm text-red-900 flex items-center gap-2">
                <iconify-icon icon="lucide:alert-triangle"></iconify-icon>
                This site has exceeded its usage limits.
                <a href="{{ route('support.create', ['type' => 'billing_issue', 'site_id' => $site->id]) }}" class="underline font-medium ml-1">Contact
                    support</a>
            </p>
        </x-card>
    @elseif($site->currentUsage?->hasAnyWarning())
        <x-card tone="warning" padding="px-5 py-4" class="mb-5">
            <p class="text-sm text-amber-900 flex items-center gap-2">
                <iconify-icon icon="lucide:alert-circle"></iconify-icon>
                This site is approaching its usage limits.
            </p>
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
                {{-- PRODUCTION (prominent) --}}
                @if ($prodEnv)
                    <x-card>
                        <x-slot:title>
                            <span class="inline-flex items-center gap-2">
                                <span
                                    class="px-1.5 py-0.5 text-[10px] font-bold rounded uppercase tracking-wide bg-purple-100 text-purple-800">Production</span>
                                Live environment
                            </span>
                        </x-slot:title>
                        @include('sites._env_row', [
                            'env' => $prodEnv,
                            'site' => $site,
                            'badge' => 'PROD',
                            'showParent' => false,
                            'prominent' => true,
                        ])
                    </x-card>
                @endif

                {{-- Non-production environments (test + previews merged) --}}
                @php
                    $allNonProd = collect([$devEnv])
                        ->filter()
                        ->merge($previews);
                    $nonProdMax = $previewMax;
                    $canAddEnv = $allNonProd->count() < $nonProdMax;
                @endphp
                <x-card title="Environments">
                    <x-slot:actions>
                        @if ($allNonProd->isNotEmpty())
                            <span class="text-xs text-slate-500 tabular-nums">{{ $allNonProd->count() }}/{{ $nonProdMax }}</span>
                        @endif
                    </x-slot:actions>

                    @if ($allNonProd->isEmpty())
                        {{-- First env: create a staging/develop environment --}}
                        <form method="POST" action="{{ route('environments.create-develop', $site->slug) }}">
                            @csrf
                            <x-empty-state icon="lucide:flask-conical" title="No environments yet"
                                description="Create a test or preview environment to verify changes before going live. You can have up to {{ $nonProdMax }}.">
                                <x-slot:action>
                                    <x-button variant="primary" icon="lucide:plus">Create environment</x-button>
                                </x-slot:action>
                            </x-empty-state>
                        </form>
                    @else
                        <div class="space-y-2">
                            @if ($devEnv)
                                @include('sites._env_row', [
                                    'env' => $devEnv,
                                    'site' => $site,
                                    'badge' => 'TEST',
                                    'showParent' => true,
                                    'prominent' => false,
                                ])
                            @endif
                            @foreach ($previews as $previewEnv)
                                @include('sites._env_row', [
                                    'env' => $previewEnv,
                                    'site' => $site,
                                    'badge' => 'PREVIEW',
                                    'showParent' => true,
                                    'prominent' => false,
                                ])
                            @endforeach
                        </div>

                        @if ($canAddEnv)
                            <details class="mt-4 pt-4 border-t border-slate-100 group">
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
                                    <form method="POST" action="{{ route('environments.create-preview', $site->slug) }}"
                                        class="mt-3 grid sm:grid-cols-[1fr,1fr,auto] gap-2">
                                        @csrf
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
                                                @foreach ($site->environments as $sourceEnv)
                                                    <option value="{{ $sourceEnv->slug }}">from {{ $sourceEnv->name }}</option>
                                                @endforeach
                                            </select>
                                        </label>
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

        {{-- Right: info + quick actions --}}
        <aside class="space-y-5">
            <x-card title="Site info">
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Type</dt>
                        <dd class="font-medium text-slate-900">{{ ucfirst($site->type) }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">PHP</dt>
                        <dd class="font-medium text-slate-900">{{ $site->php_version }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Billing</dt>
                        <dd class="font-medium text-slate-900">{{ ucfirst($site->billing_status) }}</dd>
                    </div>
                    @if ($site->isInTrialPeriod() && $site->billing_status === 'free')
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Trial ends</dt>
                            <dd class="font-medium text-slate-900">{{ $site->trial_ends_at?->format('d M Y') }}</dd>
                        </div>
                    @endif
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Site updates</dt>
                        <dd class="font-medium text-slate-900">
                            {{ $site->auto_security_updates ? $updatePolicyLabel : 'Off' }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Database</dt>
                        <dd class="font-medium text-slate-900">{{ $site->usesMariadb() ? 'MariaDB' : 'SQLite' }}</dd>
                    </div>
                </dl>
            </x-card>

            {{-- Custom domain --}}
            <x-card title="Custom domain">
                @if ($site->custom_domain)
                    @php
                        $dnsTone =
                            ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$site->domain_status] ?? 'neutral';
                        $sslTone = ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$site->ssl_status] ?? 'neutral';
                    @endphp
                    <code class="text-sm bg-slate-100 px-2 py-1 rounded block mb-3 truncate">{{ $site->custom_domain }}</code>
                    <div class="flex gap-1.5 mb-3 flex-wrap">
                        <x-badge :tone="$dnsTone">DNS: {{ ucfirst($site->domain_status) }}</x-badge>
                        <x-badge :tone="$sslTone">SSL: {{ ucfirst($site->ssl_status) }}</x-badge>
                    </div>
                    @if ($site->domain_status !== 'verified')
                        <p class="text-xs text-slate-600 mb-1">Add at your registrar:</p>
                        <code class="block bg-slate-50 border border-slate-200 p-2 rounded text-[11px] font-mono break-all">CNAME {{ $site->custom_domain }} →
                            {{ $site->slug }}.{{ config('lifna.domain') }}</code>
                        @if ($site->domain_check_error)
                            <p class="text-xs text-red-600 mt-1">{{ $site->domain_check_error }}</p>
                        @endif
                        @if ($site->domain_last_checked_at)
                            <p class="text-xs text-slate-400 mt-1">Last checked {{ $site->domain_last_checked_at->diffForHumans() }}</p>
                        @endif
                        <form method="POST" action="{{ route('sites.domain.verify', $site->slug) }}" class="mt-2">
                            @csrf
                            <x-button variant="ghost" size="sm">Verify now</x-button>
                        </form>
                    @endif
                @else
                    <p class="text-sm text-slate-500 mb-3">No custom domain yet. Add one when ready to go live.</p>
                    @if ($site->isFree())
                        <button type="button" onclick="window.openConfirmModal('plan-modal-{{ $site->slug }}')"
                            class="w-full inline-flex items-center justify-center gap-2 px-3 py-2 text-xs font-medium text-slate-500 bg-slate-50 border border-slate-200 rounded-lg hover:bg-slate-100">
                            <iconify-icon icon="lucide:lock" class="text-slate-400"></iconify-icon>
                            Requires paid plan — view options
                        </button>
                    @else
                        <form method="POST" action="{{ route('sites.domain', $site->slug) }}" class="space-y-2">
                            @csrf
                            <input type="text" name="custom_domain" placeholder="www.example.com" required
                                class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            <x-button variant="primary" size="sm" class="w-full">Add domain</x-button>
                        </form>
                        <p class="text-xs text-slate-400 mt-2">Adding a domain activates billing at £25/month.</p>
                    @endif
                @endif
            </x-card>

            {{-- Storage — auto-refreshes on page load via AJAX so the user
                 never sees a stale "Measured 6 minutes ago". Manual Refresh
                 button stays as a no-reload override. --}}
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
                        // Auto-refresh the storage card on page load + when the Refresh
                        // button is clicked. Server-renders the inner HTML so colour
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

                        // Auto-fire on page load (silent, so the card just updates in
                        // place once the measurement returns — usually under a second).
                        refresh(true);

                        if (button) button.addEventListener('click', () => refresh(false));
                    })
                    ();
                </script>
            @endonce

            {{-- Database tier (only when SQLite) --}}
            @unless ($site->usesMariadb())
                <x-card title="Database">
                    <x-badge tone="neutral">SQLite</x-badge>
                    <p class="text-xs text-slate-500 mt-2">Default. Free, fast, single-writer. Best for previews + low-traffic sites.</p>
                    @if ($site->isFree())
                        <button type="button" onclick="window.openConfirmModal('plan-modal-{{ $site->slug }}')"
                            class="mt-3 w-full inline-flex items-center justify-center gap-2 px-3 py-2 text-xs font-medium text-slate-500 bg-slate-50 border border-slate-200 rounded-lg hover:bg-slate-100">
                            <iconify-icon icon="lucide:lock" class="text-slate-400"></iconify-icon>
                            Requires paid plan — view options
                        </button>
                    @else
                        <form method="POST" action="{{ route('sites.database.promote', $site->slug) }}" class="mt-3"
                            onsubmit="return confirm('Promote this site to MariaDB? Each env is backed up first; data is migrated and the runner restarts. If anything fails the site auto-reverts to SQLite.')">
                            @csrf
                            <x-button variant="primary" size="sm" icon="lucide:arrow-up-circle" class="w-full">Upgrade to MariaDB</x-button>
                        </form>
                    @endif
                </x-card>
            @endunless

            {{-- Plan activation modal (shared by Database + Custom domain lock buttons) --}}
            @if ($site->isFree())
                <x-confirm-modal id="plan-modal-{{ $site->slug }}" title="Activate your Live site plan"
                    message="Unlock MariaDB, custom domains, and all production features." confirmLabel="Activate — £25/mo" confirmTone="primary"
                    cancelLabel="Maybe later" :action="route('sites.billing.activate', $site->slug)">
                    <x-slot:extra>
                        <ul class="space-y-1.5 text-sm text-slate-700">
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                                MariaDB database</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                                Custom domain + SSL</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon>
                                20,000 visits/month</li>
                            <li class="flex items-center gap-2"><iconify-icon icon="lucide:check" class="text-emerald-600 flex-shrink-0"></iconify-icon> 1 GB
                                database + 10 GB files</li>
                        </ul>
                    </x-slot:extra>
                </x-confirm-modal>
            @endif

            {{-- Add-ons --}}
            <x-card title="Add-ons">
                <form method="POST" action="{{ route('sites.addons', $site->slug) }}" class="space-y-3">
                    @csrf
                    <label class="flex items-start gap-3 text-sm cursor-pointer">
                        <input type="checkbox" name="redis_enabled" value="1" {{ $site->redis_enabled ? 'checked' : '' }}
                            class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        <div class="min-w-0">
                            <div class="font-medium text-slate-900">Redis cache <span class="text-xs text-emerald-700 ml-1">free</span></div>
                            <div class="text-xs text-slate-500">Page + entity cache. Faster page loads.</div>
                        </div>
                    </label>
                    <label class="flex items-start gap-3 text-sm cursor-pointer">
                        <input type="checkbox" name="solr_enabled" value="1" {{ $site->solr_enabled ? 'checked' : '' }}
                            class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                        <div class="min-w-0">
                            <div class="font-medium text-slate-900">Apache Solr <span
                                    class="text-xs text-purple-700 ml-1">+£{{ number_format(config('lifna.solr.price_pence') / 100, 2) }}/mo</span></div>
                            <div class="text-xs text-slate-500">Search API backend.</div>
                        </div>
                    </label>
                    <x-button variant="primary" size="sm" class="w-full">Save add-ons</x-button>
                    <p class="text-xs text-slate-400">Envs auto-restart to apply.</p>
                </form>
            </x-card>

            {{-- Email --}}
            <x-card>
                <x-slot:title>Email</x-slot:title>
                <x-slot:actions><a href="{{ route('sites.email', $site->slug) }}"
                        class="text-xs text-purple-700 hover:text-purple-900 font-medium">Configure →</a></x-slot:actions>
                @if ($site->email_use_platform_relay)
                    <x-badge tone="success">Platform relay</x-badge>
                    <p class="text-xs text-slate-500 mt-2">Up to {{ number_format(config('lifna.platform_smtp.monthly_quota')) }} emails/month included.</p>
                @else
                    <x-badge tone="neutral">Custom SMTP</x-badge>
                    <p class="text-xs text-slate-500 mt-2 truncate">{{ $site->smtp_host }}:{{ $site->smtp_port }}</p>
                @endif
            </x-card>

            {{-- Quick links --}}
            <x-card title="Quick links">
                <nav class="space-y-1 -mx-2">
                    <a href="{{ route('sites.env-vars', $site->slug) }}"
                        class="flex items-center gap-2 px-2 py-1.5 text-sm text-slate-600 hover:text-purple-800 hover:bg-purple-50 rounded-lg">
                        <iconify-icon icon="lucide:key-round"></iconify-icon> Project variables
                        @php $projectVarCount = count($site->getEnvVarsDecrypted()); @endphp
                        @if ($projectVarCount > 0)
                            <span
                                class="ml-auto inline-flex items-center justify-center px-1.5 py-0.5 text-xs bg-purple-100 text-purple-800 rounded-full">{{ $projectVarCount }}</span>
                        @endif
                    </a>
                    <a href="{{ route('security-updates.index', $site->slug) }}"
                        class="flex items-center gap-2 px-2 py-1.5 text-sm text-slate-600 hover:text-purple-800 hover:bg-purple-50 rounded-lg">
                        <iconify-icon icon="lucide:refresh-cw"></iconify-icon> Site updates
                    </a>
                    <a href="{{ route('exports.create', $site->slug) }}"
                        class="flex items-center gap-2 px-2 py-1.5 text-sm text-slate-600 hover:text-purple-800 hover:bg-purple-50 rounded-lg">
                        <iconify-icon icon="lucide:download"></iconify-icon> Download for DDEV
                    </a>
                    <a href="{{ route('support.create', ['type' => 'general', 'site_id' => $site->id]) }}"
                        class="flex items-center gap-2 px-2 py-1.5 text-sm text-slate-600 hover:text-purple-800 hover:bg-purple-50 rounded-lg">
                        <iconify-icon icon="lucide:message-circle"></iconify-icon> Get support
                    </a>
                </nav>
            </x-card>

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
