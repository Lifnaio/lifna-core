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
    $storage = app(\App\Services\UsageService::class)->storageStatus($site);
    $overview = app(\App\Services\SiteOverview::class);
    $notLiveEnvs = $overview->notLiveEnvironments($site);
    $card = app(\App\Services\SiteCardSummary::class)->for($site);
    $notLive = in_array($card['health']['label'], ['Not live yet', 'Setup not finished', 'Being created', 'Setup failed'], true);
    $latest = $overview->latestDeployment($site);
    $performance = $overview->performance($site);
    $securityReviews = $overview->securityReviews($site);
    $recent = $overview->recent($site);
    $hostingServer = app(\App\Services\SiteCardSummary::class)->server($site);
    $deletionWaiting = $site->deletionWaitingReason();
    $canDeploy = auth()->user()?->can('deploy', $site) ?? false;
    $needsInstaller = $deployCount === 0 && $site->status === 'active' && !$prodEnv?->drupal_installed_at;
    // Where a site still being made has got to, shown until Drupal is set up.
    $newSiteStep = match (true) {
        in_array($site->status, ['provisioning', 'failed'], true) => 3,
        $needsInstaller => 4,
        default => null,
    };
    $isFreeTrial = $site->isFree() && $site->isInTrialPeriod();
    $trialEndsAt = $site->trial_ends_at ?? $site->created_at?->copy()->addDays(max(1, (int) config('lifna.free_trial_days')));
    $trialDaysLeft = $trialEndsAt ? max(0, (int) ceil(now()->diffInDays($trialEndsAt, false))) : 0;
    $trialNeedsYou = $site->isFree() && (!$isFreeTrial || $trialDaysLeft <= 7);
    $currentUsage = $site->currentUsage;
    $usageLimitSummary = collect($currentUsage?->activeLimitDetails() ?? [])
        ->pluck('summary')
        ->join(', ', ' and ');
    $usagePlanUrl = route('sites.usage', $site->slug);
    $openUrl = $prodEnv ? route('environments.open', [$site->slug, $prodEnv->slug]) : $site->default_domain_url;
    $hasNextSteps = $needsInstaller || ($prodEnv && $prodPendingDeploys->isNotEmpty()) || $securityReviews !== [] || $trialNeedsYou;
    // What "Needs you" lists with its own button is not repeated as a note in the status list.
    $listedBelow = array_filter(['Security' => $securityReviews !== [], 'Next deployment' => $prodPendingDeploys->isNotEmpty(), 'First deployment' => $prodPendingDeploys->isNotEmpty()]);
    $statusItems = array_map(
        fn(array $item): array => isset($listedBelow[$item['name']]) && $item['status'] === 'warning' ? \Illuminate\Support\Arr::except($item, 'note') : $item,
        app(\App\Services\SiteStatusSummary::class)->for($site),
    );
    $environmentRows = collect([$prodEnv, $devEnv])
        ->filter()
        ->merge($previews);
@endphp
<x-app-layout :title="$site->name" :currentSite="$site" :topChrome="false">
    {{-- The live-action-strip below polls actions.json directly. Only fall back to a full reload when the site is
         provisioning but has no active action row to poll. --}}
    @if ($site->status === 'provisioning' && !$hasActiveAction)
        <script>
            window.lifnaAutoRefreshSeconds = 8;
        </script>
    @endif

    <x-page-header :title="$site->name" :breadcrumbs="[['label' => 'Sites', 'url' => route('sites.index')], ['label' => $site->name]]">
        <x-slot:meta>
            <span class="flex items-center gap-1.5" data-site-state><x-lifna::status-dot :tone="$card['health']['tone']"
                    :label="$card['health']['label']" />{{ $card['health']['label'] }}</span>
            <x-lifna::link :href="$openUrl" :external="true" class="font-mono text-xs">{{ $card['host'] }}</x-lifna::link>
            <span class="font-mono text-xs">PHP {{ $prodEnv?->phpVersion() ?? $site->php_version }}</span>
            <span>{{ $card['hosting'] === 'Your server' ? 'Your server' : 'Lifna’s server' }} · {{ $card['plan'] }}</span>
            @if ($site->git_repository_url)
                <span class="flex items-center gap-1.5"><x-lifna::brand-logo brand="github" size="sm" /><x-lifna::link :href="$site->git_repository_url" :external="true"
                        :subtle="true">Repository</x-lifna::link></span>
            @endif
        </x-slot:meta>
        <x-slot:actions>
            @if ($site->status === 'active' && $prodEnv)
                {{-- Nothing is served before a first successful deploy, so there is no site to visit yet. --}}
                @unless ($notLive)
                    <x-button variant="secondary" icon="lucide:external-link" :href="$openUrl" target="_blank" rel="noopener">Visit site</x-button>
                @endunless
                @if ($canDeploy)
                    <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $prodEnv->slug]) }}" data-deploy-form>
                        @csrf
                        <x-button type="submit" variant="secondary" icon="lucide:rocket" :disabled="$hasActiveAction">Deploy</x-button>
                    </form>
                @endif
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($newSiteStep !== null)
        @include('sites.partials.new-site-steps', ['current' => $newSiteStep, 'failed' => $site->status === 'failed', 'class' => 'mb-6 max-w-3xl'])
    @endif

    @if ($deletionWaiting !== null)
        <x-lifna::alert tone="warning" title="This site is not deleted yet" class="mb-6" data-site-deletion-waiting>
            {{ $deletionWaiting }} Lifna tries again every hour and removes the site once the server confirms.
            @if ($site->runsOnOwnServer())
                If the server is gone for good, <x-lifna::link :href="route('servers.index')">remove it from Lifna</x-lifna::link> and the deletion finishes.
            @endif
        </x-lifna::alert>
    @endif

    {{-- Problems that stop the site working or being billed come before everything else. --}}
    @if (in_array($site->billing_status, ['past_due', 'restricted', 'suspended', 'cancelled'], true))
        @php
            [$billingCopy, $billingTone] = match ($site->billing_status) {
                'past_due' => ['Payment failed. Update your card, or deploys will be blocked in 7 days.', 'warning'],
                'restricted' => ['Deploys and domain changes are blocked because of unpaid invoices. Update your card to restore them.', 'warning'],
                'suspended' => ['This site is suspended for non-payment. Update your card to bring it back online.', 'danger'],
                'cancelled' => ['This site has been cancelled.', 'neutral'],
            };
        @endphp
        <x-lifna::alert :tone="$billingTone" class="mb-6" data-site-billing-alert>
            {{ $billingCopy }} <x-lifna::link :href="route('workspace.billing')">Update billing</x-lifna::link>
        </x-lifna::alert>
    @elseif ($site->billing_status === 'billing_required')
        <x-lifna::alert tone="warning" class="mb-6" data-site-billing-alert>
            A payment method is needed to activate your custom domain.
            <x-lifna::link :href="route('support.create', ['type' => 'billing_issue'])">Contact support</x-lifna::link> or add a payment method.
        </x-lifna::alert>
    @endif

    @if ($currentUsage?->over_limit || $currentUsage?->hasAnyWarning())
        <x-lifna::alert :tone="$currentUsage->over_limit ? 'danger' : 'warning'" :title="$currentUsage->over_limit ? 'This site has exceeded its usage limits.' : 'This site is approaching its usage limits.'" class="mb-6" data-site-usage-alert>
            {{ $usageLimitSummary !== '' ? $usageLimitSummary . '.' : 'Open the usage page to review the current monthly usage.' }}
            <x-slot:actions>
                <x-lifna::button variant="secondary" size="sm" :href="$usagePlanUrl">View usage</x-lifna::button>
                @if ($currentUsage->over_limit)
                    <x-lifna::button variant="ghost" size="sm" :href="route('support.create', ['type' => 'billing_issue', 'site_id' => $site->id])">Contact support</x-lifna::button>
                @endif
            </x-slot:actions>
        </x-lifna::alert>
    @endif

    <x-lifna::health-summary class="mb-6" title="Site status" :items="$statusItems" data-site-status />

    {{-- Live action strip: provisioning, deploys and syncs. "Deploy" drops its progress card into this slot. --}}
    <div data-live-action-slot @class(['mb-6' => $hasActiveAction])>
        @if ($hasActiveAction)
            <x-live-action-strip :action="$activeAction" :site="$site" />
        @endif
    </div>

            @if ($hasNextSteps)
                <section aria-labelledby="next-h" class="mb-6" data-site-next-steps>
                    <h2 id="next-h" class="mb-3 text-sm font-semibold text-fg">Needs you</h2>
                    <div class="divide-y divide-line rounded-card border border-line bg-surface">
                        @if ($needsInstaller)
                            <div class="flex flex-wrap items-center justify-between gap-3 p-4" data-site-installer>
                                <div class="min-w-0">
                                    <p class="font-medium text-fg">Finish the Drupal installer</p>
                                    <p class="mt-0.5 text-fg-muted">Until it is done, visitors see the setup page. Then add a test environment and your domain.
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @if ($prodEnv && Gate::allows('update', $site))
                                        <form method="POST" action="{{ route('environments.restart-installer', [$site->slug, $prodEnv->slug]) }}"
                                            data-confirm="Anything the Drupal installer has already set up is removed."
                                            data-confirm-title="Start the installer over?" data-confirm-label="Start over">
                                            @csrf
                                            <x-button type="submit" variant="ghost" icon="lucide:rotate-ccw"
                                                title="Use this if the installer says it can only be continued in the browser session that started it">Start
                                                over</x-button>
                                        </form>
                                    @endif
                                    <x-button variant="secondary" icon="lucide:external-link" :href="$openUrl" target="_blank" rel="noopener">Open
                                        installer</x-button>
                                </div>
                            </div>
                        @endif
                        {{-- One release point for Production. Pilot deploys its own update environments. --}}
                        @if ($prodEnv && $prodPendingDeploys->isNotEmpty())
                            @php $first = $prodPendingDeploys->first(); @endphp
                            <div class="flex flex-wrap items-center justify-between gap-3 p-4" data-site-pending-deploy>
                                <div class="min-w-0">
                                    <p class="font-medium text-fg">
                                        {{ $prodPendingDeploys->count() . ' ' . str('change')->plural($prodPendingDeploys->count()) . ' ready to deploy to Production' }}
                                    </p>
                                    <p class="mt-0.5 text-fg-muted">
                                        {{ \Illuminate\Support\Str::limit(strtok((string) ($first->commit_message ?? $first->branch), "\n"), 80) }}
                                        · <span class="font-mono text-xs">{{ substr($first->commit_hash ?? '', 0, 7) ?: 'no hash' }}</span>
                                        · pushed {{ $first->created_at->diffForHumans() }}@if ($prodPendingDeploys->count() > 1)
                                            , and {{ $prodPendingDeploys->count() - 1 }} more
                                        @endif
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <x-button variant="secondary" :href="route('deployments.index', [$site->slug, 'env' => $prodEnv->slug])">See changes</x-button>
                                    @can('deploy', $site)
                                        <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $prodEnv->slug]) }}" data-deploy-form>
                                            @csrf
                                            <x-button type="submit" variant="secondary" icon="lucide:rocket" :disabled="$prodEnv->status === 'deploying'">
                                                {{ $prodEnv->status === 'deploying' ? 'Deploy in progress' : 'Release' }}
                                            </x-button>
                                        </form>
                                    @endcan
                                </div>
                            </div>
                        @endif
                        @foreach ($securityReviews as $review)
                            <div class="flex flex-wrap items-center justify-between gap-3 p-4" data-site-security-review>
                                <div class="min-w-0">
                                    <p class="flex flex-wrap items-center gap-2 font-medium text-fg">{{ $review['heading'] }}
                                        @if (in_array($review['severity'], ['critical', 'high'], true))
                                            <x-lifna::badge tone="danger">{{ ucfirst($review['severity']) }}</x-lifna::badge>
                                        @elseif ($review['severity'])
                                            <x-lifna::badge tone="warning">{{ ucfirst($review['severity']) }}</x-lifna::badge>
                                        @endif
                                    </p>
                                    <p class="mt-0.5 text-fg-muted"><span class="font-mono text-xs">{{ $review['title'] }}</span> · {{ $review['detail'] }}
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @if ($review['preview'])
                                        <x-button variant="secondary" icon="lucide:external-link" :href="$review['preview']" target="_blank" rel="noopener">Open
                                            preview</x-button>
                                    @endif
                                    <x-button variant="secondary" :href="$review['review']">{{ $review['blocked'] ? 'See why' : 'Review' }}</x-button>
                                </div>
                            </div>
                        @endforeach
                        @if ($trialNeedsYou)
                            <div class="flex flex-wrap items-center justify-between gap-3 p-4" data-site-trial-step>
                                <div class="min-w-0">
                                    <p class="font-medium text-fg">
                                        {{ $isFreeTrial ? 'The free trial ends in ' . $trialDaysLeft . ' ' . str('day')->plural($trialDaysLeft) : 'The free trial has ended' }}
                                    </p>
                                    <p class="mt-0.5 text-fg-muted">This site is on the earlier per-site plan. Activate its Live plan to keep it and connect
                                        your domain.</p>
                                </div>
                                @can('update', $site)
                                    <x-button variant="secondary" :href="route('sites.settings', $site->slug) . '#plan'">See the plan</x-button>
                                @endcan
                            </div>
                        @endif
                    </div>
                </section>
            @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div class="min-w-0 space-y-6">
            <section aria-labelledby="latest-deploy-h" class="rounded-card border border-line bg-surface p-4" data-site-latest-deploy>
                <div class="mb-3 flex items-center justify-between gap-3">
                    <h2 id="latest-deploy-h" class="text-sm font-semibold text-fg">Latest production deployment</h2>
                    <x-lifna::link :href="route('deployments.index', [$site->slug, 'env' => $prodEnv?->slug])" :subtle="true">All deployments</x-lifna::link>
                </div>
                @if ($latest)
                    <p class="flex flex-wrap items-center gap-2">
                        <x-lifna::badge :tone="$latest['tone']">{{ $latest['status'] }}</x-lifna::badge>
                        <a href="{{ $latest['href'] }}" class="font-medium text-fg hover:underline hover:underline-offset-4">{{ $latest['title'] }}</a>
                    </p>
                    <p class="mt-1 text-fg-muted">
                        @if ($latest['hash'])
                            <span class="font-mono text-xs">{{ $latest['hash'] }}</span> ·
                        @endif {{ $latest['by'] }} {{ $latest['when'] }}@if ($latest['duration'])
                                · {{ $latest['duration'] }}
                            @endif
                    </p>
                @else
                    <p class="text-fg-muted">Nothing has been deployed to Production yet.</p>
                @endif
            </section>

            <section aria-labelledby="env-h" class="rounded-card border border-line bg-surface" data-site-environments>
                <div class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
                    <h2 id="env-h" class="text-sm font-semibold text-fg">Environments</h2>
                    <x-lifna::link :href="route('sites.environments', $site->slug)" :subtle="true">Manage</x-lifna::link>
                </div>
                @if ($environmentRows->isEmpty())
                    <p class="px-4 py-3 text-fg-muted">Production is created with the site.</p>
                @else
                    <ul class="divide-y divide-line">
                        @foreach ($environmentRows as $environment)
                            @php
                                [$envTone, $envState] = $overview->environmentState($environment, $notLiveEnvs);
                            @endphp
                            <li class="flex items-start justify-between gap-3 px-4 py-3">
                                <span class="min-w-0">
                                    <a href="{{ route('environments.show', [$site->slug, $environment->slug]) }}"
                                        class="font-medium text-fg hover:underline hover:underline-offset-4">{{ $overview->environmentLabel($environment) }}</a>
                                    <span class="block break-all font-mono text-xs text-fg-muted">{{ $environment->branch }}</span>
                                </span>
                                <span class="flex flex-shrink-0 flex-col items-end gap-1">
                                    <span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot :tone="$envTone"
                                            :label="$envState" />{{ $envState }}</span>
                                    @if ($environment->pendingDeployments->isNotEmpty())
                                        <span class="text-xs text-fg-muted" data-env-deploy-ready>Deploy waiting</span>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section aria-labelledby="recent-h" data-site-recent>
                <div class="mb-3 flex items-center justify-between gap-3">
                    <h2 id="recent-h" class="text-sm font-semibold text-fg">What changed recently</h2>
                    <x-lifna::link :href="route('actions.index', $site->slug)" :subtle="true">All activity</x-lifna::link>
                </div>
                <div class="rounded-card border border-line bg-surface p-4">
                    @include('components.partials.recent-timeline', ['recent' => $recent])
                </div>
            </section>
        </div>

        <div class="min-w-0 space-y-6">
            <section aria-labelledby="perf-h" class="rounded-card border border-line bg-surface p-4" data-site-performance>
                <div class="mb-3 flex items-center justify-between gap-3">
                    <h2 id="perf-h" class="text-sm font-semibold text-fg">Performance, last 24 hours</h2>
                    @if (app(\App\Services\RadarService::class)->enabled())
                        <x-lifna::link :href="route('sites.radar', $site->slug)" :subtle="true">Monitoring</x-lifna::link>
                    @endif
                </div>
                @if ($notLive)
                    <p class="text-fg-muted" data-performance-waiting>
                        {{ $card['health']['label'] === 'Setup not finished' ? 'Uptime and performance start once the Drupal installer is finished.' : 'Uptime and performance start once a deployment to Production succeeds.' }}
                    </p>
                @elseif ($performance && $performance['requests'] > 0)
                    <dl class="grid grid-cols-3 gap-4">
                        <div>
                            <dt class="text-xs text-fg-muted">Requests</dt>
                            <dd class="font-mono text-lg text-fg">{{ number_format($performance['requests']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-fg-muted">Median response</dt>
                            <dd class="font-mono text-lg text-fg">{{ $performance['median_ms'] !== null ? number_format($performance['median_ms']) . ' ms' : '–' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-fg-muted">Server errors</dt>
                            <dd class="font-mono text-lg text-fg">{{ number_format($performance['server_errors']) }}</dd>
                        </div>
                    </dl>
                @elseif ($performance)
                    <p class="text-fg-muted">No visits recorded on Production in the last 24 hours. Figures appear about a minute after it serves its first pages.
                    </p>
                @else
                    <p class="text-fg-muted">Performance tracking is not turned on for this installation.</p>
                @endif
            </section>

            @php($canOpenServer = (bool) $site->server?->isOwnedBy(auth()->user()))
            <x-lifna::card title="Hosting" :level="2" data-site-hosting>
                @if ($site->isDedicated())
                    <p class="mb-3 flex flex-wrap items-center gap-2">
                        @if ($site->server)
                            @if ($canOpenServer)
                                <a href="{{ route('servers.show', $site->server) }}"
                                    class="font-mono text-xs font-medium text-fg hover:underline hover:underline-offset-4">{{ $site->server->name }}</a>
                            @else
                                <span class="font-mono text-xs font-medium text-fg">{{ $site->server->name }}</span>
                            @endif
                        @endif
                        <span class="text-fg-muted">{{ $canOpenServer ? 'Your server' : 'Server of the site owner' }}</span>
                    </p>
                    @if ($hostingServer)
                        <div class="space-y-3">
                            @foreach ($hostingServer['meters'] as $meter => $percent)
                                <x-lifna::progress :label="'Server ' . strtolower($meter)" :value="$percent" />
                            @endforeach
                        </div>
                        <p class="mt-3 text-xs text-fg-muted">Figures are for the whole server, not this site alone.</p>
                    @endif
                    <p class="mt-3 text-sm text-fg-muted" data-staging-server>Staging and previews:
                        {{ $site->stagingServer ? $site->stagingServer->name : 'on the same server' }}.
                        @can('update', $site)
                            <x-lifna::link :href="route('sites.settings', [$site->slug, 'tab' => 'plan']) . '#staging-server'">Change</x-lifna::link>
                        @endcan
                    </p>
                    @if ($canOpenServer && config('lifna.pod.enabled'))
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-button variant="secondary" size="sm" :href="route('servers.show', $site->server)">Open the server</x-button>
                            @if ($site->server->canResize())
                                <x-button variant="ghost" size="sm" icon="lucide:scaling" :href="route('servers.size', $site->server)">Resize</x-button>
                            @endif
                        </div>
                    @endif
                @else
                    @if ($site->ownServer())
                        <p class="text-fg"><span class="font-mono">{{ $site->ownServer()->name }}</span> <span class="text-fg-muted">Your server</span></p>
                        <p class="mt-1 text-fg-muted">Lifna's pooled server, now in your account. The sites already on it stay there.</p>
                        @if ($site->ownServer()->isOwnedBy(auth()->user()))
                            <x-button class="mt-3" variant="secondary" size="sm" :href="route('servers.show', $site->ownServer())">Open the server</x-button>
                        @endif
                    @else
                        <p class="text-fg">Lifna’s server</p>
                        <p class="mt-1 text-fg-muted">This site runs on one of Lifna’s own servers. There is nothing here to set up.</p>
                    @endif
                @endif
            </x-lifna::card>

            {{-- Storage is measured lazily by UsageService; Refresh re-measures without a reload. --}}
            <x-lifna::card title="Storage" :level="2" data-storage-card data-refresh-url="{{ route('sites.storage.refresh', $site->slug) }}">
                <x-slot:actions>
                    <button type="button" data-storage-refresh
                        class="inline-flex items-center gap-1 rounded text-xs font-medium text-fg-muted underline-offset-4 hover:text-fg hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/30 disabled:cursor-not-allowed disabled:opacity-50">
                        <iconify-icon data-storage-refresh-icon icon="lucide:refresh-cw" class="text-xs" aria-hidden="true"></iconify-icon>
                        <span data-storage-refresh-label>Refresh</span>
                    </button>
                </x-slot:actions>
                <div data-storage-body>
                    @include('sites._storage_card_body', ['site' => $site, 'storage' => $storage])
                </div>
                <x-lifna::link :href="$usagePlanUrl" :subtle="true" class="mt-3 inline-block text-xs">Storage over time</x-lifna::link>
            </x-lifna::card>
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
        </div>
    </div>

    @include('sites.partials.deploy-script')
</x-app-layout>
