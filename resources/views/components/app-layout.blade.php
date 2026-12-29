@props(['title' => 'Dashboard', 'currentSite' => null, 'currentEnvironment' => null, 'topChrome' => null])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — Lifna</title>
    <x-lifna::theme-script />
    <x-favicon />
    <x-session-guard />
    <x-poll-guard />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/confirm.js'])
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <x-app-notifications />
</head>

<body class="h-full bg-canvas text-sm text-fg antialiased">
    @php
        $user = auth()->user();
        $navigation = app(\App\Services\AppNavigation::class);
        $slug = request()->route('slug');
        $contextSite = $currentSite ?? ($slug ? \App\Models\Site::where('slug', $slug)->first() : null);
        $workspaceNav = $navigation->workspace($user);
        $siteNav = $contextSite ? $navigation->site($contextSite) : [];
        $siteList = $navigation->sites($user, $contextSite);
        $teams = $navigation->teams($user);
        $adminNav = $navigation->admin($user);
        $planPrompt = $navigation->planPrompt($user);
        $supportGrant = $contextSite ? app(\App\Services\SupportAccess::class)->activeFor($contextSite) : null;
        $terms = app(\App\Services\Legal\TermsAcceptance::class);
        $termsPrompt = $terms->isOutstanding($user) && !request()->routeIs('terms.review') ? $terms->deadline() : null;
        $endedDrupal = $contextSite ? app(\App\Services\EndOfLifeService::class)->endedDrupalMajor($contextSite) : null;
        $onAdmin = $adminNav !== [] && request()->routeIs('admin.*');
        $context = $navigation->context($contextSite, $workspaceNav, $onAdmin);
        $toggleLabel =
            ['site' => 'Open site navigation', 'admin' => 'Open Lifna admin navigation', 'account' => 'Open account navigation'][$context] ??
            'Open team navigation';
        $sidebarLabel = ['site' => 'Site', 'admin' => 'Lifna admin', 'account' => 'Account'][$context] ?? 'Team';
        $currentTeam = collect($teams['teams'])->firstWhere('current', true);
        $teamIdentity = implode(
            ' · ',
            array_filter([$currentTeam['description'] ?? null, trans_choice('{0} No sites|{1} 1 site|[2,*] :count sites', count($siteList))]),
        );
        $siteServer = $contextSite?->ownServer()?->name;
        $hostingLabel = $contextSite
            ? ($contextSite->isDedicated() || $siteServer
                ? 'Your server' . ($siteServer ? ' · ' . $siteServer : '')
                : 'Lifna’s server')
            : null;
        $initials = fn(string $name): string => strtoupper(
            collect(preg_split('/\s+/', trim($name)))->filter()->take(2)->map(fn($word) => mb_substr($word, 0, 1))->join(''),
        );
    @endphp

    @foreach ($teams['teams'] as $index => $team)
        <form id="team-switch-{{ $index }}" method="POST" action="{{ $team['action'] }}" hidden>@csrf</form>
    @endforeach
    <form id="sign-out" method="POST" action="{{ route('logout') }}" hidden>@csrf</form>

    <x-lifna::app-shell>
        <x-slot:header>
            {{-- Like Pilot: no top bar on wide screens; below 64em a slim bar opens the sidebar as a drawer. --}}
            <x-lifna::app-header :mobile-only="true">
                <x-slot:start>
                    <x-lifna::nav-toggle for="workspace-nav" :label="$toggleLabel" />
                    <a href="{{ route('sites.index') }}" class="flex flex-shrink-0 items-center rounded-control" aria-label="Lifna Cloud, all sites">
                        <x-lifna-brand::logo product="cloud" />
                    </a>
                </x-slot:start>
                <x-slot:end>
                    <x-lifna::command-trigger variant="icon" />
                </x-slot:end>
            </x-lifna::app-header>
        </x-slot:header>
        <x-slot:sidebar>
            <x-lifna::app-sidebar id="workspace-nav" :label="$sidebarLabel" width="lg" :collapsible="true" persist="lifna-cloud-sidebar" :data-site-nav="$context === 'site' ? true : null"
                :data-workspace-nav="in_array($context, ['team', 'none', 'admin'], true) ? true : null" :data-account-nav="$context === 'account' ? true : null">
                <x-slot:header>
                    {{-- One named region, so the logo, switcher and search sit in a landmark rather than loose beside the navigation. --}}
                    <section aria-label="{{ ['site' => 'Current site', 'account' => 'Your account', 'admin' => 'Lifna admin'][$context] ?? 'Current team' }}"
                        class="flex flex-col gap-2">
                        <div class="flex items-center justify-between gap-2 max-lg:hidden">
                            <a href="{{ route('sites.index') }}" data-sidebar-hide class="flex min-w-0 items-center rounded-control px-1"
                                aria-label="Lifna Cloud, all sites">
                                <x-lifna-brand::logo product="cloud" />
                            </a>
                            <x-lifna::nav-toggle for="workspace-nav" action="collapse" />
                        </div>
                        @if ($context === 'site')
                            <div class="flex flex-col gap-2">
                                <x-lifna::nav-item :href="route('sites.index')" icon="lucide:arrow-left" data-all-sites>All sites</x-lifna::nav-item>
                                <div>
                                    <x-lifna::workspace-switcher id="site-switcher" kind="site" :current="$contextSite->name" variant="field" :workspaces="$siteList"
                                        group-label="Sites" data-site-switcher>
                                        @include('components.partials.site-switcher-actions')
                                    </x-lifna::workspace-switcher>
                                    <p data-sidebar-hide class="mt-1.5 flex items-center gap-1.5 px-1 text-xs text-fg-muted" data-site-hosting>
                                        <iconify-icon icon="{{ $contextSite->isDedicated() ? 'lucide:server' : 'lucide:cloud' }}"
                                            aria-hidden="true"></iconify-icon>
                                        <span class="truncate">{{ $hostingLabel }}</span>
                                    </p>
                                    @if ($workingOn = $navigation->currentEnvironment($contextSite))
                                        <a data-sidebar-hide href="{{ $workingOn['href'] }}" data-current-environment title="Open {{ $workingOn['label'] }}"
                                            class="mt-1 flex min-h-7 items-center gap-1.5 rounded-control px-1 text-xs text-fg hover:underline hover:underline-offset-4 max-lg:min-h-9">
                                            <iconify-icon icon="{{ $workingOn['icon'] }}" class="flex-shrink-0 text-fg-muted"
                                                aria-hidden="true"></iconify-icon>
                                            <span class="sr-only">{{ $workingOn['remembered'] ? 'Last worked on' : 'Working on environment' }}</span>
                                            <span
                                                @class(['truncate', 'text-fg-muted' => $workingOn['remembered']])>{{ $workingOn['remembered'] ? 'Last on ' . $workingOn['label'] : $workingOn['label'] }}</span>
                                        </a>
                                    @endif
                                </div>
                            </div>
                        @elseif ($context === 'account')
                            <div class="flex flex-col gap-2">
                                <x-lifna::nav-item :href="route('sites.index')" icon="lucide:arrow-left" data-all-sites>All sites</x-lifna::nav-item>
                                <div class="flex min-w-0 items-center gap-2 px-1.5 py-1" data-account-identity>
                                    <span
                                        class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-subtle text-2xs font-semibold text-fg-muted ring-1 ring-line"
                                        aria-hidden="true">{{ $initials($user->name) }}</span>
                                    <span data-sidebar-hide class="min-w-0">
                                        <span class="block truncate text-sm font-medium text-fg">{{ $user->name }}</span>
                                        <span class="block truncate text-xs text-fg-muted">{{ $user->email }}</span>
                                    </span>
                                </div>
                            </div>
                        @elseif ($context === 'admin')
                            <div>
                                <p class="px-1 py-1"><x-lifna::badge tone="neutral" icon="lucide:shield" data-admin-badge>Lifna admin</x-lifna::badge></p>
                            </div>
                        @else
                            <div>
                                @include('components.partials.team-switcher', ['id' => 'team-switcher', 'teams' => $teams, 'variant' => 'field'])
                                <p data-sidebar-hide class="mt-1.5 truncate px-1 text-xs text-fg-muted" data-team-identity>{{ $teamIdentity }}</p>
                            </div>
                        @endif
                        <x-lifna::command-trigger class="max-lg:hidden" />
                    </section>
                </x-slot:header>
                <x-lifna::nav-section>
                    @foreach (['site' => $siteNav, 'admin' => $adminNav, 'account' => $navigation->account()][$context] ?? $workspaceNav as $item)
                        <x-lifna::nav-item :href="$item['href']" :icon="$item['icon']" :active="$item['active']" :count="$item['count']"
                            :countLabel="$item['countLabel']">{{ $item['label'] }}</x-lifna::nav-item>
                    @endforeach
                </x-lifna::nav-section>
                <x-slot:footer>
                    <section aria-label="Your account and theme" class="flex w-full min-w-0 items-center justify-between gap-2">
                        <x-lifna::dropdown id="account-menu" align="left" class="min-w-0 flex-1">
                            <x-slot:trigger>
                                <button type="button" id="account-menu-button" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false"
                                    aria-controls="account-menu-menu" data-workspace-trigger
                                    class="flex min-h-9 w-full min-w-0 items-center gap-2 rounded-control px-1.5 text-left transition-colors hover:bg-subtle">
                                    <span
                                        class="flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full bg-subtle text-2xs font-semibold text-fg-muted ring-1 ring-line"
                                        aria-hidden="true">{{ $initials($user->name) }}</span>
                                    <span data-sidebar-label class="min-w-0 flex-1 truncate text-sm font-medium text-fg">{{ $user->name }}</span>
                                    <iconify-icon icon="lucide:chevrons-up-down" data-sidebar-hide class="flex-shrink-0 text-sm text-fg-muted"
                                        aria-hidden="true"></iconify-icon>
                                    <span class="sr-only">, account menu</span>
                                </button>
                            </x-slot:trigger>
                            <x-slot:header>
                                <p class="truncate px-1.5 pt-1 text-sm font-medium text-fg">{{ $user->name }}</p>
                                <p class="truncate px-1.5 pb-1 text-xs text-fg-muted">{{ $user->email }}</p>
                            </x-slot:header>
                            <x-lifna::dropdown-item :href="route('account.show')" icon="lucide:user-round">Account</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('account.show', ['tab' => 'connected'])" icon="lucide:plug">Integrations</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('workspace.billing')" icon="lucide:credit-card">Billing</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item :href="route('support.index')" icon="lucide:life-buoy">Help and support</x-lifna::dropdown-item>
                            @if (app(\App\Services\Feedback\FeatureBacklog::class)->enabled())
                                <x-lifna::dropdown-item :href="route('feature-requests.index')" icon="lucide:lightbulb">Feature requests</x-lifna::dropdown-item>
                            @endif
                            @if (config('lifna.uptime.status_page_url'))
                                <x-lifna::dropdown-item :href="config('lifna.uptime.status_page_url')" icon="lucide:radio-tower" target="_blank" rel="noopener">Lifna
                                    status</x-lifna::dropdown-item>
                            @endif
                            @if ($onAdmin)
                                <x-lifna::dropdown-separator />
                                <x-lifna::dropdown-item :href="route('sites.index')" icon="lucide:arrow-left">Back to {{ $teams['current'] }}</x-lifna::dropdown-item>
                            @elseif ($adminNav !== [])
                                @php
                                    $adminCount = collect($adminNav)->sum(fn($item) => (int) $item['count']);
                                @endphp
                                <x-lifna::dropdown-separator />
                                <x-lifna::dropdown-item :href="route('admin.dashboard')" icon="lucide:shield" data-admin-link>
                                    Lifna admin
                                    @if ($adminCount > 0)
                                        <x-lifna::badge tone="warning" class="ml-2" data-nav-count>
                                            <span aria-hidden="true">{{ $adminCount }}</span>
                                            <span class="sr-only">{{ collect($adminNav)->pluck('countLabel')->filter()->join(', ') }}</span>
                                        </x-lifna::badge>
                                    @endif
                                </x-lifna::dropdown-item>
                            @endif
                            <x-lifna::dropdown-separator />
                            <x-lifna::dropdown-item icon="lucide:log-out" data-submit-form="sign-out">Sign out</x-lifna::dropdown-item>
                            @if (filled(config('lifna.app_version')))
                                <x-lifna::dropdown-separator />
                                <a href="{{ config('lifna.app_version_url') ?: '#' }}" target="_blank" rel="noopener" data-app-version
                                    class="block px-2.5 py-1.5 text-xs text-fg-muted hover:text-fg">Lifna {{ config('lifna.app_version') }}, release notes</a>
                            @endif
                        </x-lifna::dropdown>
                        <x-lifna::theme-toggle data-sidebar-hide class="flex-shrink-0" />
                    </section>
                </x-slot:footer>
            </x-lifna::app-sidebar>
        </x-slot:sidebar>

        <div class="mx-auto min-w-0 max-w-7xl flex-1 px-4 pb-24 pt-6 md:px-8 md:pt-8">
            @if ($supportGrant && !$onAdmin && !request()->routeIs('sites.support-access'))
                @php
                    $isSupport = $user->isAdmin() && !$user->can('viewAsMember', $contextSite);
                    $supportUntil = $supportGrant->expires_at->format('j M, H:i T');
                @endphp
                <x-lifna::alert tone="warning" class="mb-6" data-support-banner>
                    {{ $isSupport ? "You're helping on a customer's site until {$supportUntil}. They can see everything you open or change." : "Lifna support can open this site until {$supportUntil}." }}
                    <x-lifna::link :href="route('sites.support-access', $contextSite->slug)">{{ $isSupport ? 'See the log' : 'Review or end access' }}</x-lifna::link>
                </x-lifna::alert>
            @endif
            {{-- v0.2 toasts are floating surfaces whose icon carries the tone, so they sit in the fixed corner region, not in the page flow. --}}
            @if (session()->hasAny(['success', 'error', 'warning', 'info']) || $errors->any())
                <x-toast-region>
                    @if (session('success'))
                        <x-toast tone="success">{{ session('success') }}</x-toast>
                    @endif
                    @if (session('error'))
                        <x-toast tone="error">{{ session('error') }}</x-toast>
                    @endif
                    @if (session('warning'))
                        <x-toast tone="warning">{{ session('warning') }}</x-toast>
                    @endif
                    @if (session('info'))
                        <x-toast tone="info">{{ session('info') }}</x-toast>
                    @endif
                    @if ($errors->any())
                        <x-toast tone="error" :autoDismissMs="0">
                            <ul class="list-disc list-inside space-y-1">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </x-toast>
                    @endif
                </x-toast-region>
            @endif

            @if ($termsPrompt)
                <aside aria-label="New terms" data-terms-prompt
                    class="mb-6 flex items-center justify-between gap-3 rounded-card border border-line bg-surface py-2 pl-4 pr-2">
                    <p class="min-w-0 text-sm text-fg"><span class="font-medium">Our terms have changed.</span> <span
                            class="text-fg-muted">{{ $termsPrompt->isFuture() ? 'Please agree by ' . $termsPrompt->format('j M Y') . '.' : 'Agree to them to make changes again.' }}</span>
                    </p>
                    <x-lifna::button size="sm" class="flex-shrink-0" :href="route('terms.review')">Read the terms</x-lifna::button>
                </aside>
            @endif

            @if ($planPrompt)
                <aside aria-label="Your plan" data-plan-prompt
                    class="mb-6 flex items-center justify-between gap-3 rounded-card border border-line bg-surface py-2 pl-4 pr-2">
                    <p class="min-w-0 text-sm text-fg"><span class="font-medium">{{ $planPrompt }}</span> <span class="text-fg-muted max-sm:hidden">Your
                            sites keep running.</span></p>
                    <x-lifna::button size="sm" class="flex-shrink-0" :href="route('workspace.subscription')">Choose a plan</x-lifna::button>
                </aside>
            @endif

            @if ($endedDrupal)
                @php $onCopy = $currentEnvironment && !$currentEnvironment->isProduction() && $endedDrupal['target']; @endphp
                <aside aria-label="Drupal {{ $endedDrupal['major'] }} end of life" class="mb-6">
                    <x-lifna::alert tone="danger" icon="lucide:shield-x" :live="false" :title="match (true) {
                        (bool) $onCopy => 'Production still needs upgrading to Drupal ' . $endedDrupal['target'],
                        (bool) $endedDrupal['target'] => 'Upgrade this site to Drupal ' . $endedDrupal['target'],
                        default => 'Drupal ' . $endedDrupal['major'] . ' has reached end of life',
                    }"
                        data-drupal-end-of-life="{{ $endedDrupal['major'] }}">
                        Production runs Drupal {{ $endedDrupal['version'] }}. Drupal {{ $endedDrupal['major'] }} reached end of life on
                        {{ $endedDrupal['ended']->format('j F Y') }} and no longer gets security fixes.
                        @if ($onCopy)
                            Test the upgrade on a copy like this one, then release it to Production.
                        @endif
                        <x-slot:actions>
                            <x-lifna::button size="sm" :href="route('docs.guides.show', 'upgrade-drupal')">How to upgrade</x-lifna::button>
                        </x-slot:actions>
                    </x-lifna::alert>
                </aside>
            @endif

            {{ $slot }}
        </div>
    </x-lifna::app-shell>
    <x-lifna::confirm-modal id="ask-first" action="" confirmTone="danger" />

    <x-lifna::command-palette :items="collect($workspaceNav)
        ->map(fn($item) => ['label' => $item['label'], 'href' => $item['href'], 'group' => 'Workspace', 'icon' => $item['icon']])
        ->merge(
            collect($siteNav)->map(fn($item) => ['label' => $item['label'], 'href' => $item['href'], 'group' => $contextSite?->name, 'icon' => $item['icon']]),
        )
        ->merge($contextSite ? $navigation->siteShortcuts($contextSite) : [])
        ->merge(
            collect($siteList)->map(
                fn($site) => ['label' => $site['name'], 'href' => $site['href'], 'group' => 'Sites', 'icon' => 'lucide:globe', 'hint' => $site['host']],
            ),
        )
        ->all()" placeholder="Search sites, environments and settings" />

    <script>
        (function() {
            window.lifnaPollLiveAction = function(strip) {
                if (!strip || strip.dataset.polling === 'true') return;

                strip.dataset.polling = 'true';
                const url = strip.dataset.pollUrl;
                const startedAt = Date.now() - parseElapsedSeconds(strip.querySelector('[data-elapsed]')?.textContent || '0s') * 1000;
                const progress = strip.querySelector('[data-progress]');
                const elapsedEl = strip.querySelector('[data-elapsed]');
                let shownSteps = '';

                // The steps may sit outside the strip: a deployment's own page shows them beside its log.
                const updateSteps = data => {
                    if (!data.steps_html || data.steps_html === shownSteps) return;
                    shownSteps = data.steps_html;
                    document.querySelectorAll(`[data-action-steps="${data.id}"]`).forEach(list => {
                        list.replaceWith(document.createRange().createContextualFragment(data.steps_html));
                    });
                };

                const updateProgress = data => {
                    const bar = progress?.querySelector('[role="progressbar"]');
                    if (!bar) return;
                    const pct = Math.max(0, Math.min(100, data.progress || 0));
                    const [label, value] = progress.firstElementChild.children;
                    if (data.message && label.textContent !== data.message) {
                        label.textContent = data.message;
                        bar.setAttribute('aria-label', data.message);
                    }
                    if (value) value.textContent = pct + '%';
                    bar.setAttribute('aria-valuenow', pct);
                    bar.firstElementChild.style.width = pct + '%';
                };

                async function tick() {
                    try {
                        const response = await fetch(url, {
                            cache: 'no-store',
                            headers: {
                                'Accept': 'application/json'
                            }
                        });
                        if (!response.ok) throw new Error('HTTP ' + response.status);
                        const data = await response.json();
                        updateProgress(data);
                        updateSteps(data);
                        document.dispatchEvent(new CustomEvent('lifna:action-progress', {
                            detail: data
                        }));

                        const queueNoteEl = strip.querySelector('[data-queue-note]');
                        if (queueNoteEl) {
                            queueNoteEl.textContent = data.queue_note || '';
                            queueNoteEl.classList.toggle('hidden', !data.queue_note);
                        }

                        const elapsedSec = Math.max(0, Math.floor((Date.now() - startedAt) / 1000));
                        if (elapsedEl) elapsedEl.textContent = formatElapsed(elapsedSec);
                        const log = strip.querySelector('[data-log-preview]');
                        if (log && data.log && log.dataset.shown !== data.log) {
                            window.lifnaLog?.set(log.dataset.logId, data.log, 'streaming');
                            log.dataset.shown = data.log;
                        }

                        if (!data.is_running) {
                            if (data.panel_html) {
                                strip.replaceWith(document.createRange().createContextualFragment(data.panel_html));
                            }
                            document.dispatchEvent(new CustomEvent('lifna:action-complete', {
                                detail: {
                                    actionId: data.id,
                                    status: data.status,
                                },
                            }));
                            return;
                        }
                    } catch (error) {
                        // A transient network failure should not make the deploy panel disappear.
                    }
                    window.lifnaWhenAwake(tick, 2000);
                }

                tick();
            };

            function parseElapsedSeconds(label) {
                const match = /^(?:(\d+)m\s+)?(\d+)s$/.exec(label.trim());
                return match ? (parseInt(match[1] || '0', 10) * 60) + parseInt(match[2], 10) : 0;
            }

            function formatElapsed(seconds) {
                return seconds < 60 ? seconds + 's' : Math.floor(seconds / 60) + 'm ' + (seconds % 60) + 's';
            }

            document.querySelectorAll('[data-live-action]').forEach(window.lifnaPollLiveAction);

            // Teams change with a POST, so their menu items submit a form instead of following a link.
            // requestSubmit, not submit(): only it fires the submit event that page scripts listen for.
            document.addEventListener('click', event => {
                const item = event.target.closest('[data-submit-form]');
                if (item) document.getElementById(item.dataset.submitForm)?.requestSubmit();
            });
        })();
    </script>
</body>

</html>
