@props(['title' => 'Dashboard', 'currentSite' => null, 'topChrome' => null])
<!DOCTYPE html>
<html data-theme="light" lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-slate-50">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — Lifna</title>
    <x-favicon />
    <x-session-guard />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    @vite('resources/css/app.css')
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background: var(--lifna-canvas);
        }

        @media (min-width: 0px) {
            #desktop-sidebar {
                --sidebar-expanded-width: 224px;
                --sidebar-collapsed-width: 64px;
                width: var(--sidebar-expanded-width);
                transition: width 150ms ease;
                background:
                    radial-gradient(circle at 50% 38%, rgba(236, 223, 255, .7), transparent 36%),
                    linear-gradient(135deg, #ffffff 0%, #f9f7ff 52%, #f4f2fb 100%);
                border-color: #d8d8e4;
                box-shadow: 0 18px 42px rgba(35, 30, 63, .14);
            }

            #desktop-sidebar.sidebar-collapsed {
                width: var(--sidebar-collapsed-width);
            }

            #desktop-sidebar.sidebar-collapsed [data-sidebar-label],
            #desktop-sidebar.sidebar-collapsed [data-sidebar-heading],
            #desktop-sidebar.sidebar-collapsed [data-site-switcher-label],
            #desktop-sidebar.sidebar-collapsed nav .truncate,
            #desktop-sidebar.sidebar-collapsed [data-account-details] {
                display: none;
            }

            #desktop-sidebar.sidebar-collapsed>div>div:first-child {
                padding-inline: 0;
            }

            #desktop-sidebar.sidebar-collapsed [data-sidebar-header] {
                display: flex;
                height: 64px;
                align-items: center;
                justify-content: center;
                padding: 0;
            }

            #desktop-sidebar.sidebar-collapsed [data-sidebar-brand] {
                display: none;
            }

            #desktop-sidebar.sidebar-collapsed [data-sidebar-expand-brand] {
                display: inline-flex;
            }

            #desktop-sidebar.sidebar-collapsed [data-sidebar-expand-brand]:hover [data-sidebar-expand-mark],
            #desktop-sidebar.sidebar-collapsed [data-sidebar-expand-brand]:focus-visible [data-sidebar-expand-mark] {
                display: none;
            }

            #desktop-sidebar.sidebar-collapsed [data-sidebar-expand-brand]:hover [data-sidebar-expand-icon],
            #desktop-sidebar.sidebar-collapsed [data-sidebar-expand-brand]:focus-visible [data-sidebar-expand-icon] {
                display: inline-flex;
            }

            #desktop-sidebar.sidebar-collapsed [data-sidebar-collapse] {
                display: none;
            }

            #desktop-sidebar.sidebar-collapsed nav a,
            #desktop-sidebar.sidebar-collapsed [data-account-toggle] {
                justify-content: center;
                height: 48px;
            }

            #desktop-sidebar.sidebar-collapsed [data-nav-badge] {
                position: absolute;
                top: 2px;
                right: 0;
                height: 18px;
                min-width: 18px;
                padding: 0 4px;
                font-size: 10px;
                box-shadow: 0 0 0 2px #fff;
            }

            #desktop-sidebar.sidebar-collapsed [data-account-toggle],
            #desktop-sidebar.sidebar-collapsed [data-account-toggle]:hover {
                padding: 0;
                background: transparent;
            }

            #desktop-sidebar.sidebar-collapsed [data-account-avatar] {
                transition: background-color 150ms ease, box-shadow 150ms ease, transform 150ms ease;
            }

            #desktop-sidebar.sidebar-collapsed [data-account-toggle]:hover [data-account-avatar],
            #desktop-sidebar.sidebar-collapsed [data-account-toggle]:focus-visible [data-account-avatar] {
                background: #f3e8ff;
                box-shadow: 0 0 0 3px rgba(147, 51, 234, 0.12);
                transform: scale(1.04);
            }

            #desktop-sidebar.sidebar-collapsed [data-account-options] {
                display: none;
            }

            #desktop-sidebar.sidebar-collapsed [data-project-switcher] {
                display: flex;
                width: 48px;
                justify-content: center;
                margin: 4px auto 0;
                padding: 4px 0 0;
                border-top: 1px solid #e2e8f0;
            }

            #desktop-sidebar.sidebar-collapsed [data-project-switcher] button {
                display: grid;
                width: 48px;
                min-width: 48px;
                max-width: 48px;
                height: 48px;
                flex: 0 0 48px;
                place-items: center;
                gap: 0;
                padding: 0;
                border-color: transparent;
                background: transparent;
                border-radius: 0.5rem;
            }

            #desktop-sidebar.sidebar-collapsed [data-project-switcher] button>span>span:not(:first-child) {
                display: none;
            }

            #desktop-sidebar.sidebar-collapsed [data-project-switcher] button>span>span:first-child {
                height: 20px;
                width: 20px;
                border: 0;
                background: transparent;
                padding: 0;
            }

            #desktop-sidebar.sidebar-collapsed {
                overflow: visible;
            }

            #desktop-sidebar.sidebar-collapsed [data-project-menu] {
                left: calc(100% + 8px);
                right: auto;
                width: var(--sidebar-expanded-width);
            }
        }

        @keyframes lifna-shimmer {
            0% {
                background-position: -30% 0;
            }

            100% {
                background-position: 130% 0;
            }
        }
    </style>
</head>

<body class="h-full text-slate-900 antialiased">
    @php
        /* Sidebar nav groups. Each item: ['label', 'icon', 'route', 'matches' (optional)]. */
        $userSites = app(\App\Services\CurrentTeam::class)
            ->sites(auth()->user())
            ->orderBy('name')
            ->withCount(['queuedDeployments', 'openPilotTasks'])
            ->get(['id', 'slug', 'name']);
        $isSitePage = $currentSite || request()->route('slug');
        $contextSite = $currentSite ?? ($isSitePage ? \App\Models\Site::where('slug', request()->route('slug'))->first() : null);
        $openSecurityTasks = $contextSite
            ? $contextSite
                ->openPilotTasks()
                ->with(['finding', 'findings'])
                ->get()
            : collect();
        $securityUpdateCount = $openSecurityTasks->count();
        $securityUpdateSeverity = $openSecurityTasks
            ->map(fn($task) => $task->highestSeverity())
            ->filter()
            ->sortByDesc(fn($severity) => ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1][$severity])
            ->first();
        $pendingDeployEnvCount = $contextSite ? $contextSite->environments()->where('type', '!=', 'update')->whereHas('pendingDeployments')->count() : 0;

        $primaryNav = [
            ['label' => 'Overview', 'icon' => 'lucide:layout-dashboard', 'route' => 'dashboard', 'matches' => ['dashboard']],
            [
                'label' => 'Sites',
                'icon' => 'lucide:globe',
                'route' => 'sites.index',
                'matches' => ['sites.*', 'environments.*', 'deployments.*', 'actions.*', 'backups.*', 'security-updates.*'],
            ],
        ];
        $pilotNav = $contextSite
            ? [
                [
                    'label' => 'Security',
                    'icon' => 'lucide:shield-check',
                    'href' => route('security-updates.index', $contextSite->slug),
                    'active' => request()->routeIs('security-updates.*'),
                    'badge' => $securityUpdateCount,
                    'severity' => $securityUpdateSeverity,
                    'badgeTone' => match ($securityUpdateSeverity) {
                        'critical', 'high' => 'bg-red-600 text-white shadow-red-900/20',
                        'medium' => 'bg-amber-500 text-white shadow-amber-900/20',
                        default => 'bg-purple-600 text-white shadow-purple-900/20',
                    },
                    'badgeLabel' =>
                        $securityUpdateCount .
                        ' ' .
                        str('security update')->plural($securityUpdateCount) .
                        ' pending' .
                        (in_array($securityUpdateSeverity, ['critical', 'high'], true) ? ', ' . $securityUpdateSeverity . ' severity' : ''),
                ],
            ]
            : [];
        $radarEnabled = $contextSite && app(\App\Services\RadarService::class)->enabled();
        $radarIssueCount = $radarEnabled ? app(\App\Services\RadarService::class)->activeIssueCount($contextSite) : 0;
        $siteNav = $contextSite
            ? [
                [
                    'label' => 'Environments',
                    'icon' => 'lucide:git-branch',
                    'href' => route('sites.show', $contextSite->slug),
                    'active' => request()->routeIs('sites.show') || request()->routeIs('environments.show'),
                    'badge' => $pendingDeployEnvCount,
                    'badgeTone' => 'deploy',
                    'badgeLabel' => trans_choice(
                        '{1} :count environment has a deploy ready|[2,*] :count environments have a deploy ready',
                        $pendingDeployEnvCount,
                    ),
                ],
                ...config('lifna.features.site_tasks')
                    ? [
                        [
                            'label' => 'Tasks',
                            'icon' => 'lucide:list-checks',
                            'href' => route('sites.tasks.index', $contextSite->slug),
                            'active' => request()->routeIs('sites.tasks.*'),
                        ],
                    ]
                    : [],
                ...$radarEnabled
                    ? [
                        [
                            'label' => 'Radar',
                            'icon' => 'lucide:radar',
                            'href' => route('sites.radar', $contextSite->slug),
                            'active' => request()->routeIs(
                                'sites.radar',
                                'environments.issues',
                                'environments.issues.*',
                                'environments.performance',
                                'environments.drupal-logs',
                            ),
                            'badge' => $radarIssueCount,
                            'badgeLabel' => trans_choice(
                                '{1} :count open issue seen in the last day|[2,*] :count open issues seen in the last day',
                                $radarIssueCount,
                            ),
                        ],
                    ]
                    : [],
                [
                    'label' => 'Deployments',
                    'icon' => 'lucide:rocket',
                    'href' => route('deployments.index', $contextSite->slug),
                    'active' => request()->routeIs('deployments.*'),
                ],
                [
                    'label' => 'Usage',
                    'icon' => 'lucide:bar-chart-3',
                    'href' => route('sites.usage', $contextSite->slug),
                    'active' => request()->routeIs('sites.usage'),
                ],
                [
                    'label' => 'Settings',
                    'icon' => 'lucide:settings',
                    'href' => route('sites.settings', $contextSite->slug),
                    'active' => request()->routeIs('sites.settings', 'sites.email', 'sites.env-vars'),
                ],
            ]
            : [];
        $contextEnvironment = null;
        if ($contextSite && request()->route('envSlug')) {
            $contextEnvironment = $contextSite->environments()->where('slug', request()->route('envSlug'))->first();
        }
        $contextEnvironment ??= $contextSite?->productionEnvironment;
        $useTopChrome = $topChrome ?? false;
    @endphp

    @if ($useTopChrome)
        <div class="min-h-full">
            <header class="border-b border-slate-200 bg-white">
                <div class="mx-auto max-w-7xl px-4 py-4 sm:px-6 lg:px-8">
                    <div class="flex flex-col gap-4">
                        <div class="flex flex-wrap items-center justify-between gap-4">
                            <a href="{{ route('dashboard') }}"
                                class="flex items-center gap-3 rounded-xl focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-purple-500">
                                <x-application-logo markClass="w-14 h-14 rounded-2xl" textClass="text-4xl font-semibold tracking-tight text-slate-950" />
                            </a>
                            <div class="flex items-center gap-4 text-sm font-bold text-slate-500">
                                <a href="{{ route('docs.index') }}" class="hover:text-slate-950">Docs</a>
                                <a href="{{ route('support.index') }}" class="hover:text-slate-950">Support</a>
                                @if (config('lifna.uptime.status_page_url'))
                                    <a href="{{ config('lifna.uptime.status_page_url') }}" target="_blank" rel="noopener"
                                        class="hover:text-slate-950">Status</a>
                                @endif
                                <a href="{{ route('account.show') }}"
                                    class="flex h-11 w-11 items-center justify-center rounded-full bg-purple-700 text-base font-extrabold text-white shadow-sm shadow-purple-900/20"
                                    aria-label="Account">
                                    {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                                </a>
                            </div>
                        </div>

                        @if ($siteNav !== [])
                            <div class="space-y-3">
                                <nav class="flex gap-2 overflow-x-auto pb-1" aria-label="Project navigation">
                                    @foreach ($siteNav as $item)
                                        <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif
                                            class="inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-sm font-bold transition-colors {{ $item['active'] ? 'bg-purple-700 text-white shadow-sm shadow-purple-900/15' : 'text-slate-600 hover:bg-slate-50 hover:text-slate-950' }}">
                                            <iconify-icon icon="{{ $item['icon'] }}" class="text-base"></iconify-icon>
                                            <span>{{ $item['label'] }}</span>
                                            @if (($item['badge'] ?? 0) > 0)
                                                <span aria-label="{{ $item['badgeLabel'] ?? $item['badge'] . ' updates found' }}"
                                                    class="rounded-full {{ $item['active'] ? 'bg-white/20 text-white' : 'bg-purple-100 text-purple-800' }} px-1.5 py-0.5 text-[10px] font-extrabold leading-none">
                                                    {{ $item['badge'] }}
                                                </span>
                                            @endif
                                        </a>
                                    @endforeach
                                </nav>

                            </div>
                        @endif
                    </div>
                </div>
            </header>

            <main>
                <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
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
            </main>
        </div>
    @else
        <div class="min-h-full flex">
            {{-- Mobile sidebar overlay --}}
            <div id="mobile-sidebar" class="hidden fixed inset-0 z-40">
                <div class="fixed inset-0 bg-slate-900/50" data-sidebar-close></div>
                <aside data-mobile-sidebar-panel tabindex="-1" role="dialog" aria-modal="true" aria-label="Lifna navigation"
                    class="fixed inset-y-0 left-0 w-72 border-r border-slate-200 bg-white shadow-2xl flex flex-col">
                    @include('components.partials.sidebar-content', [
                        'userSites' => $userSites,
                        'contextSite' => $contextSite,
                        'siteNav' => $siteNav,
                        'pilotNav' => $pilotNav,
                    ])
                </aside>
            </div>

            {{-- Desktop sidebar --}}
            <aside id="desktop-sidebar"
                class="sticky top-4 my-4 ml-3 hidden h-[calc(100vh-2rem)] flex-shrink-0 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg shadow-slate-200/70 lg:flex">
                <div class="flex flex-col w-full">
                    @include('components.partials.sidebar-content', [
                        'userSites' => $userSites,
                        'contextSite' => $contextSite,
                        'siteNav' => $siteNav,
                        'pilotNav' => $pilotNav,
                    ])
                </div>
            </aside>

            {{-- Main content --}}
            <div class="flex-1 flex flex-col min-w-0">
                <div class="flex bg-white border-b border-slate-200 px-4 py-3 items-center justify-between lg:hidden">
                    <a href="{{ route('dashboard') }}" class="flex items-center gap-2">
                        <x-application-logo markClass="w-8 h-8 rounded-lg" textClass="text-lg font-semibold text-slate-950" />
                    </a>
                    <button id="mobile-menu-toggle" type="button"
                        class="p-2 text-slate-400 hover:text-slate-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500"
                        aria-label="Open navigation" aria-controls="mobile-sidebar" aria-expanded="false">
                        <iconify-icon icon="lucide:menu" class="text-2xl"></iconify-icon>
                    </button>
                </div>

                {{-- overflow-x-clip, not overflow-auto: a scroll container here breaks position: sticky in page content. --}}
                <main class="min-w-0 flex-1 overflow-x-clip">
                    <div class="w-full px-4 py-6 sm:px-6 xl:px-8">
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
                </main>
            </div>
        </div>
    @endif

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
                                state === 'success' ? 'text-slate-900' :
                                state === 'failed' ? 'text-red-800' :
                                state === 'warning' ? 'text-amber-800' :
                                state === 'running' ? 'rounded-md bg-purple-50 px-3 text-purple-950 font-semibold' :
                                'text-slate-600'
                            );
                        }
                        if (icon) {
                            icon.className = 'flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 ' +
                                (state === 'success' ? '' : 'bg-white ') +
                                (
                                    state === 'success' ? 'border-emerald-500 bg-emerald-500 text-white' :
                                    state === 'failed' ? 'border-red-600 text-red-600' :
                                    state === 'warning' ? 'border-amber-600 text-amber-600' :
                                    state === 'running' ? 'border-purple-600 text-purple-700' :
                                    'border-slate-300 text-slate-400'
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
                    window.setTimeout(tick, 2000);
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

            const sidebar = document.getElementById('mobile-sidebar');
            const open = document.getElementById('mobile-menu-toggle');
            if (sidebar && open) {
                const setSidebarOpen = isOpen => {
                    sidebar.classList.toggle('hidden', !isOpen);
                    open.setAttribute('aria-expanded', String(isOpen));
                    document.body.classList.toggle('overflow-hidden', isOpen);

                    if (isOpen) {
                        sidebar.querySelector('button[data-sidebar-close]')?.focus();
                    }
                };

                open.addEventListener('click', () => setSidebarOpen(true));
                sidebar.querySelectorAll('[data-sidebar-close]').forEach(el =>
                    el.addEventListener('click', () => setSidebarOpen(false)));
                sidebar.querySelectorAll('a').forEach(link =>
                    link.addEventListener('click', () => setSidebarOpen(false)));
                document.addEventListener('keydown', e => {
                    if (e.key === 'Escape' && !sidebar.classList.contains('hidden')) {
                        setSidebarOpen(false);
                        open.focus();
                    }
                });
            }
        })();
    </script>
</body>

</html>
