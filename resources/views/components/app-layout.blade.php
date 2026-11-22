@props(['title' => 'Dashboard', 'currentSite' => null, 'topChrome' => null])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-slate-50">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — Lifna</title>
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com?plugins=forms,typography,line-clamp"></script>
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'sans-serif']
                    },
                    colors: {
                        // Lock the platform purple to #6D28D9 (Tailwind purple-700).
                        purple: {
                            50: '#faf5ff',
                            100: '#f3e8ff',
                            200: '#e9d5ff',
                            300: '#d8b4fe',
                            400: '#c084fc',
                            500: '#a855f7',
                            600: '#9333ea',
                            700: '#6D28D9',
                            800: '#5b21b6',
                            900: '#4c1d95'
                        }
                    }
                }
            }
        }
    </script>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background: #F8FAFC;
        }

        @media (min-width: 1024px) {
            #desktop-sidebar {
                --sidebar-expanded-width: 236px;
                --sidebar-collapsed-width: 72px;
                width: var(--sidebar-expanded-width);
                transition: width 150ms ease;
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

            #desktop-sidebar.sidebar-collapsed > div > div:first-child {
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

            #desktop-sidebar.sidebar-collapsed [data-project-switcher] button > span > span:not(:first-child) {
                display: none;
            }

            #desktop-sidebar.sidebar-collapsed [data-project-switcher] button > span > span:first-child {
                height: 20px;
                width: 20px;
                border: 0;
                background: transparent;
                padding: 0;
            }
        }
    </style>
</head>

<body class="h-full text-slate-900 antialiased">
    @php
        /* Sidebar nav groups. Each item: ['label', 'icon', 'route', 'matches' (optional)]. */
        $userSites = auth()
            ->user()
            ->sites()
            ->orderBy('name')
            ->get(['id', 'slug', 'name']);
        $isSitePage = $currentSite || request()->route('slug');
        $contextSite = $currentSite ?? ($isSitePage ? \App\Models\Site::where('slug', request()->route('slug'))->first() : null);
        $securityUpdateCount = $contextSite
            ? $contextSite
                ->pilotTasks()
                ->whereIn('state', [
                    'detected',
                    'planning',
                    'branch_created',
                    'update_applied',
                    'environment_building',
                    'testing',
                    'ci_pending',
                    'ready_for_review',
                    'needs_review',
                ])
                ->count()
            : 0;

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
                    'label' => 'Drupal security updates',
                    'icon' => 'lucide:shield-check',
                    'href' => route('security-updates.index', $contextSite->slug),
                    'active' => request()->routeIs('security-updates.*'),
                    'badge' => $securityUpdateCount,
                ],
            ]
            : [];
        $siteNav = $contextSite
            ? [
                [
                    'label' => 'Environments',
                    'icon' => 'lucide:git-branch',
                    'href' => route('sites.show', $contextSite->slug),
                    'active' => request()->routeIs('sites.show') || request()->routeIs('environments.show'),
                ],
                [
                    'label' => 'Tasks',
                    'icon' => 'lucide:list-checks',
                    'href' => route('sites.tasks.index', $contextSite->slug),
                    'active' => request()->routeIs('sites.tasks.*'),
                ],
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
                    'label' => 'Env variables',
                    'icon' => 'lucide:key-round',
                    'href' => route('sites.env-vars', $contextSite->slug),
                    'active' => request()->routeIs('sites.env-vars'),
                ],
                [
                    'label' => 'Settings',
                    'icon' => 'lucide:settings',
                    'href' => route('sites.settings', $contextSite->slug),
                    'active' => request()->routeIs('sites.settings') || request()->routeIs('sites.email'),
                ],
            ]
            : [];
        $contextEnvironment = null;
        if ($contextSite && request()->route('envSlug')) {
            $contextEnvironment = $contextSite
                ->environments()
                ->where('slug', request()->route('envSlug'))
                ->first();
        }
        $contextEnvironment ??= $contextSite?->productionEnvironment;
        $useTopChrome =
            $topChrome ??
            !$contextSite && !request()->routeIs('admin.*') && !request()->routeIs('agency.*') && !request()->routeIs('account.password.required');
    @endphp

    @if ($useTopChrome)
        <div class="min-h-full">
            <header class="border-b border-slate-200 bg-white">
                <div class="mx-auto max-w-7xl px-4 py-4 sm:px-6 lg:px-8">
                    <div class="flex flex-col gap-4">
                        <div class="flex flex-wrap items-center justify-between gap-4">
                            <a href="{{ route('dashboard') }}"
                                class="flex items-center gap-3 rounded-xl focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-purple-500">
                                <x-application-logo markClass="w-14 h-14 rounded-2xl" textClass="text-4xl font-extrabold tracking-tight text-slate-950" />
                            </a>
                            <div class="flex items-center gap-4 text-sm font-bold text-slate-500">
                                <a href="{{ route('docs.index') }}" class="hover:text-slate-950">Docs</a>
                                <a href="{{ route('support.index') }}" class="hover:text-slate-950">Support</a>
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
                                                <span aria-label="{{ $item['badge'] }} updates found"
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
                    <div class="space-y-3 mb-4">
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
                    </div>

                    {{ $slot }}
                </div>
            </main>
        </div>
    @else
        <div class="min-h-full flex">
            {{-- Mobile sidebar overlay --}}
            <div id="mobile-sidebar" class="lg:hidden fixed inset-0 z-40 hidden">
                <div class="fixed inset-0 bg-slate-900/50" data-sidebar-close></div>
                <aside data-mobile-sidebar-panel tabindex="-1" role="dialog" aria-modal="true" aria-label="Lifna navigation" class="fixed inset-y-0 left-0 w-72 border-r border-slate-200 bg-white shadow-2xl flex flex-col">
                    @include('components.partials.sidebar-content', [
                        'userSites' => $userSites,
                        'contextSite' => $contextSite,
                        'siteNav' => $siteNav,
                        'pilotNav' => $pilotNav,
                    ])
                </aside>
            </div>

            {{-- Desktop sidebar --}}
            <aside id="desktop-sidebar" class="hidden lg:sticky lg:top-0 lg:flex lg:h-screen lg:flex-shrink-0 border-r border-slate-200 bg-white">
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
                <div class="lg:hidden bg-white border-b border-slate-200 px-4 py-3 flex items-center justify-between">
                    <a href="{{ route('dashboard') }}" class="flex items-center gap-2">
                        <x-application-logo markClass="w-8 h-8 rounded-lg" textClass="text-lg font-extrabold text-slate-950" />
                    </a>
                    <button id="mobile-menu-toggle" type="button"
                        class="p-2 text-slate-400 hover:text-slate-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500"
                        aria-label="Open navigation" aria-controls="mobile-sidebar" aria-expanded="false">
                        <iconify-icon icon="lucide:menu" class="text-2xl"></iconify-icon>
                    </button>
                </div>

                <main class="flex-1 overflow-y-auto">
                    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
                        <div class="space-y-3 mb-4">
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
                        </div>

                        {{ $slot }}
                    </div>
                </main>
            </div>
        </div>
    @endif

    <script>
        (function() {
            const sidebar = document.getElementById('mobile-sidebar');
            const open = document.getElementById('mobile-menu-toggle');
            if (sidebar && open) {
                const setSidebarOpen = isOpen => {
                    sidebar.classList.toggle('hidden', !isOpen);
                    open.setAttribute('aria-expanded', String(isOpen));
                    document.body.classList.toggle('overflow-hidden', isOpen);

                    if (isOpen) {
                        sidebar.querySelector('[data-sidebar-close]')?.focus();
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
            // Auto-dismiss toasts honouring data-auto-dismiss (ms). 0 disables.
            document.querySelectorAll('[data-toast]').forEach(t => {
                const ms = parseInt(t.dataset.autoDismiss ?? '5000', 10);
                if (ms > 0) setTimeout(() => t.remove(), ms);
            });
        })();
    </script>
</body>

</html>
