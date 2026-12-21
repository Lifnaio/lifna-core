@props(['title' => 'Dashboard', 'currentSite' => null, 'topChrome' => null])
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
    @vite('resources/css/app.css')
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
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
        $onAdmin = $adminNav !== [] && request()->routeIs('admin.*');
        $headerNav = $onAdmin ? $adminNav : $workspaceNav;
        $currentSection = collect($siteNav)->firstWhere('active', true)['label'] ?? 'Sections';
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
            <x-lifna::app-header>
                <x-slot:start>
                    <x-lifna::nav-toggle for="workspace-nav" />
                    <a href="{{ route('sites.index') }}" class="flex flex-shrink-0 items-center rounded-control" aria-label="Lifna Cloud, all sites">
                        <x-lifna-brand::logo product="cloud" />
                    </a>
                    <span class="hidden text-line-control md:inline" aria-hidden="true">/</span>
                    @if ($onAdmin)
                        <x-lifna::badge tone="warning" icon="lucide:shield" class="hidden md:inline-flex" data-admin-badge>Lifna admin</x-lifna::badge>
                    @else
                        @include('components.partials.team-switcher', ['id' => 'team-switcher', 'teams' => $teams, 'class' => 'hidden md:block'])
                    @endif
                    @if ($contextSite)
                        {{-- Organisation / Site: only present inside a site. Below lg it moves to the bar under the header. --}}
                        <span class="hidden text-line-control lg:inline" aria-hidden="true">/</span>
                        <x-lifna::workspace-switcher id="site-switcher" variant="inline" kind="site" :current="$contextSite->name" :workspaces="$siteList" group-label="Sites"
                            title="{{ $contextSite->name }}" data-site-switcher class="hidden lg:block [&_button]:max-w-[7.5rem] xl:[&_button]:max-w-[16rem]">
                            @include('components.partials.site-switcher-actions')
                        </x-lifna::workspace-switcher>
                    @endif
                </x-slot:start>
                <x-lifna::top-nav id="workspace-nav" :label="$onAdmin ? 'Lifna admin navigation' : 'Primary navigation'" data-workspace-nav :class="$contextSite ? 'xl:ml-2' : 'lg:ml-4'">
                    @foreach ($headerNav as $item)
                        <x-lifna::nav-item :href="$item['href']" :icon="$item['icon']" :active="$item['active']" :count="$item['count']"
                            :countLabel="$item['countLabel']">{{ $item['label'] }}</x-lifna::nav-item>
                    @endforeach
                    @unless ($onAdmin)
                        <x-slot:drawerFooter>
                            @include('components.partials.team-switcher', [
                                'id' => 'team-switcher-drawer',
                                'teams' => $teams,
                                'variant' => 'field',
                            ])
                        </x-slot:drawerFooter>
                    @endunless
                </x-lifna::top-nav>
                <x-slot:end>
                    <x-lifna::command-trigger :class="$contextSite ? 'hidden !w-56 2xl:flex' : 'hidden !w-56 xl:flex'" />
                    <x-lifna::command-trigger variant="icon" :class="$contextSite ? '2xl:hidden' : 'xl:hidden'" />
                    <x-lifna::dropdown id="account-menu" align="right">
                        <x-slot:trigger>
                            <button type="button" id="account-menu-button" data-lifna-menu-button aria-haspopup="menu" aria-expanded="false"
                                aria-controls="account-menu-menu" class="flex h-10 w-10 items-center justify-center rounded-full lg:h-8 lg:w-8">
                                <span
                                    class="flex h-7 w-7 items-center justify-center rounded-full bg-subtle text-2xs font-semibold text-fg-muted ring-1 ring-line"
                                    aria-hidden="true">{{ $initials($user->name) }}</span>
                                <span class="sr-only">{{ $user->name }}, account menu</span>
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
                        <div class="flex items-center justify-between gap-3 px-2.5 py-1.5">
                            <span class="text-sm text-fg">Theme</span>
                            <x-lifna::theme-toggle />
                        </div>
                        <x-lifna::dropdown-separator />
                        <x-lifna::dropdown-item icon="lucide:log-out" data-submit-form="sign-out">Sign out</x-lifna::dropdown-item>
                        @if (filled(config('lifna.app_version')))
                            <x-lifna::dropdown-separator />
                            <a href="{{ config('lifna.app_version_url') ?: '#' }}" target="_blank" rel="noopener" data-app-version
                                class="block px-2.5 py-1.5 text-xs text-fg-muted hover:text-fg">Lifna {{ config('lifna.app_version') }}, release notes</a>
                        @endif
                    </x-lifna::dropdown>
                </x-slot:end>
            </x-lifna::app-header>
        </x-slot:header>

        @if ($contextSite)
            <x-slot:sidebar>
                <x-lifna::app-sidebar id="site-nav" label="{{ $contextSite->name }} sections" width="sm">
                    <x-lifna::nav-section>
                        @foreach ($siteNav as $item)
                            <x-lifna::nav-item :href="$item['href']" :icon="$item['icon']" :active="$item['active']" :count="$item['count']"
                                :countLabel="$item['countLabel']">{{ $item['label'] }}</x-lifna::nav-item>
                        @endforeach
                    </x-lifna::nav-section>
                </x-lifna::app-sidebar>
            </x-slot:sidebar>
            <div class="flex items-center justify-between gap-3 border-b border-line bg-surface px-4 py-2 lg:hidden">
                <x-lifna::workspace-switcher id="site-switcher-bar" variant="inline" kind="site" :current="$contextSite->name" :workspaces="$siteList" group-label="Sites"
                    class="min-w-0">
                    @include('components.partials.site-switcher-actions')
                </x-lifna::workspace-switcher>
                <x-lifna::nav-toggle for="site-nav" icon="lucide:panel-left" class="flex-shrink-0">{{ $currentSection }}</x-lifna::nav-toggle>
            </div>
        @endif

        <div class="mx-auto min-w-0 max-w-6xl flex-1 px-4 pb-24 pt-6 md:px-8 md:pt-8">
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

            {{ $slot }}
        </div>
    </x-lifna::app-shell>

    <x-lifna::command-palette :items="collect($workspaceNav)
        ->map(fn($item) => ['label' => $item['label'], 'href' => $item['href'], 'group' => 'Workspace', 'icon' => $item['icon']])
        ->merge(
            collect($siteNav)->map(fn($item) => ['label' => $item['label'], 'href' => $item['href'], 'group' => $contextSite?->name, 'icon' => $item['icon']]),
        )
        ->merge(
            collect($siteList)->map(
                fn($site) => ['label' => $site['name'], 'href' => $site['href'], 'group' => 'Sites', 'icon' => 'lucide:globe', 'hint' => $site['host']],
            ),
        )
        ->all()" placeholder="Search sites and pages" />

    <script>
        (function() {
            window.lifnaPollLiveAction = function(strip) {
                if (!strip || strip.dataset.polling === 'true') return;

                strip.dataset.polling = 'true';
                const url = strip.dataset.pollUrl;
                const startedAt = Date.now() - parseElapsedSeconds(strip.querySelector('[data-elapsed]')?.textContent || '0s') * 1000;
                const barEl = strip.querySelector('[data-progress-bar]');
                const pctEl = strip.querySelector('[data-progress-pct]');
                const stepWrap = strip.querySelector('[data-step]');
                const stepEl = strip.querySelector('[data-step-text]');
                const elapsedEl = strip.querySelector('[data-elapsed]');
                const shimmer = strip.querySelector('[data-shimmer]');
                let lastPct = parseInt(pctEl?.textContent ?? '0', 10);
                let lastChangeMs = Date.now();

                const updateOperationSteps = steps => {
                    steps.forEach(step => {
                        const item = strip.querySelector(`[data-operation-step][data-step-key="${step.key}"]`);
                        if (!item) return;
                        const icon = item.querySelector('[data-step-icon]');
                        const content = item.querySelector('[data-step-content]');
                        const state = step.status || 'pending';
                        if (content) {
                            content.className = 'min-h-7 min-w-0 break-words pb-3 text-sm font-medium leading-6 ' + (
                                state === 'success' ? 'text-fg' :
                                state === 'failed' ? 'text-danger-fg' :
                                state === 'warning' ? 'text-warning-fg' :
                                state === 'running' ? 'rounded-md bg-accent-soft px-3 text-accent-fg font-semibold' :
                                'text-fg-muted'
                            );
                        }
                        if (icon) {
                            icon.className = 'flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 ' +
                                (state === 'success' ? '' : 'bg-surface ') +
                                (
                                    state === 'success' ? 'border-success bg-success-solid text-success-on' :
                                    state === 'failed' ? 'border-danger text-danger-fg' :
                                    state === 'warning' ? 'border-warning text-warning-fg' :
                                    state === 'running' ? 'border-accent text-accent-fg' :
                                    'border-line-control text-fg-subtle'
                                );
                            icon.innerHTML = state === 'success' ?
                                '<iconify-icon icon="lucide:check" class="text-sm"></iconify-icon>' :
                                state === 'failed' ?
                                '<iconify-icon icon="lucide:x" class="text-sm"></iconify-icon>' :
                                state === 'warning' ?
                                '<iconify-icon icon="lucide:triangle-alert" class="text-sm"></iconify-icon>' :
                                state === 'running' ?
                                '<iconify-icon icon="lucide:loader-2" class="text-sm animate-spin"></iconify-icon>' :
                                '<span class="h-1.5 w-1.5 rounded-full bg-current opacity-40"></span>';
                        }
                    });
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
                        const pct = Math.max(0, Math.min(100, data.progress || 0));
                        if (pct !== lastPct) {
                            lastPct = pct;
                            lastChangeMs = Date.now();
                        }
                        if (barEl) barEl.style.width = pct + '%';
                        if (pctEl) pctEl.textContent = pct + '%';
                        strip.setAttribute('aria-valuenow', pct);
                        updateOperationSteps(data.steps || []);

                        if (stepEl && data.message) {
                            stepEl.textContent = data.message;
                            stepWrap?.classList.remove('hidden');
                        }

                        const queueNoteEl = strip.querySelector('[data-queue-note]');
                        if (queueNoteEl) {
                            queueNoteEl.textContent = data.queue_note || '';
                            queueNoteEl.classList.toggle('hidden', !data.queue_note);
                        }

                        const elapsedSec = Math.max(0, Math.floor((Date.now() - startedAt) / 1000));
                        if (elapsedEl) elapsedEl.textContent = formatElapsed(elapsedSec);
                        if (shimmer) shimmer.style.opacity = (Date.now() - lastChangeMs) > 3000 && data.is_running ? '1' : '0';
                        const log = strip.querySelector('[data-log-preview]');
                        if (log && data.log && log.textContent !== data.log) log.textContent = data.log;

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

            document.addEventListener('click', event => {
                const button = event.target.closest('[data-copy-log]');
                if (!button) return;

                const log = button.closest('[data-live-action]')?.querySelector('[data-log-preview]')?.textContent || '';
                navigator.clipboard?.writeText(log).then(() => {
                    const label = button.textContent;
                    button.textContent = 'Copied';
                    window.setTimeout(() => {
                        button.textContent = label;
                    }, 1500);
                });
            });

            // Teams change with a POST, so their menu items submit a form instead of following a link.
            document.addEventListener('click', event => {
                const item = event.target.closest('[data-submit-form]');
                if (item) document.getElementById(item.dataset.submitForm)?.submit();
            });
        })();
    </script>
</body>

</html>
