@props(['userSites', 'contextSite', 'siteNav', 'pilotNav' => []])

@php
    $navLinkBase =
        'group relative flex min-h-10 items-center gap-3 rounded-xl px-3 py-2 text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300';
    $navLinkActive = 'bg-purple-700 text-white shadow-sm shadow-purple-900/20';
    $navLinkInactive = 'text-slate-600 hover:bg-slate-100 hover:text-slate-950';
    $navIconBase = 'flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg transition-colors';
    $navIconActive = 'bg-white/15 text-white';
    $navIconInactive = 'text-slate-400 group-hover:bg-white group-hover:text-slate-700';
    $navMarkerBase = 'absolute left-0 top-2 bottom-2 w-1 rounded-r-full bg-purple-700 transition-opacity';
    $sectionLabelClass = 'px-3 mb-2 truncate text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400';
    $siteStatusTone = match ($contextSite?->status) {
        'active' => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        'provisioning' => 'bg-sky-50 text-sky-700 ring-sky-200',
        'failed' => 'bg-red-50 text-red-700 ring-red-200',
        'billing_required' => 'bg-amber-50 text-amber-700 ring-amber-200',
        default => 'bg-slate-100 text-slate-600 ring-slate-200',
    };
@endphp

{{-- Logo + project switcher --}}
<div class="px-4 pt-4 pb-3">
    <div data-sidebar-header class="grid grid-cols-[minmax(0,1fr)_40px] items-center gap-1 px-1 pb-3">
        <a href="{{ route('dashboard') }}" data-sidebar-brand
            class="flex min-w-0 items-center gap-2 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-purple-300">
            <x-application-logo markClass="w-10 h-10 rounded-xl" textClass="text-2xl font-extrabold tracking-tight text-slate-950" />
        </a>
        <button type="button" data-sidebar-expand-brand title="Expand sidebar"
            class="hidden h-12 w-12 items-center justify-center rounded-lg text-slate-700 transition-colors hover:bg-white/70 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600"
            aria-label="Expand sidebar" aria-controls="desktop-sidebar">
            <span data-sidebar-expand-mark class="flex h-10 w-10 items-center justify-center">
                <x-application-logo :showText="false" markClass="h-10 w-10 rounded-lg" />
            </span>
            <iconify-icon data-sidebar-expand-icon icon="lucide:panel-left-open" class="hidden text-xl" aria-hidden="true"></iconify-icon>
        </button>
        <button type="button" data-sidebar-collapse
            class="hidden h-10 w-10 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-white hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600 lg:flex"
            aria-label="Collapse sidebar" aria-controls="desktop-sidebar" aria-expanded="true">
            <iconify-icon icon="lucide:panel-left-close" class="text-xl"></iconify-icon>
        </button>
        <button type="button" data-sidebar-close
            class="lg:hidden flex h-9 w-9 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300"
            aria-label="Close navigation">
            <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
        </button>
    </div>

    @if ($contextSite)
        <div class="relative mt-4" data-project-switcher>
            <button type="button" data-project-toggle aria-haspopup="menu" aria-expanded="false"
                class="group w-full rounded-2xl border border-slate-200 bg-slate-50 p-3 text-left shadow-sm shadow-slate-200/60 transition-colors hover:border-purple-200 hover:bg-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
                <span class="flex items-start gap-3">
                    <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-xl bg-purple-100 text-purple-700 ring-1 ring-purple-200">
                        <iconify-icon icon="lucide:folder-kanban" class="text-lg"></iconify-icon>
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400">Current site</span>
                            <iconify-icon icon="lucide:chevrons-up-down"
                                class="flex-shrink-0 text-slate-400 transition-colors group-hover:text-slate-700"></iconify-icon>
                        </span>
                        <span data-site-switcher-label class="mt-1 block truncate text-sm font-bold text-slate-950">{{ $contextSite->name }}</span>
                        <span
                            class="mt-2 inline-flex max-w-full items-center rounded-full px-2 py-0.5 text-[11px] font-bold capitalize ring-1 {{ $siteStatusTone }}">
                            {{ str_replace('_', ' ', $contextSite->status) }}
                        </span>
                    </span>
                </span>
            </button>
            <div data-project-menu role="menu" aria-label="Switch project"
                class="absolute left-0 right-0 z-30 mt-2 hidden max-h-72 overflow-y-auto rounded-2xl border border-slate-200 bg-white p-1 shadow-xl shadow-slate-950/20">
                @foreach ($userSites as $s)
                    @php($isCurrentProject = $s->id === $contextSite->id)
                    <a href="{{ route('sites.show', $s->slug) }}" role="menuitem"
                        class="flex items-center gap-2 rounded-xl px-3 py-2.5 text-sm transition-colors {{ $isCurrentProject ? 'bg-purple-50 font-semibold text-purple-800' : 'text-slate-700 hover:bg-slate-50' }}">
                        <iconify-icon icon="lucide:globe"
                            class="flex-shrink-0 text-base {{ $isCurrentProject ? 'text-purple-600' : 'text-slate-400' }}"></iconify-icon>
                        <span class="truncate">{{ $s->name }}</span>
                        @if ($s->id === $contextSite->id)
                            <iconify-icon icon="lucide:check" class="ml-auto flex-shrink-0 text-purple-700"></iconify-icon>
                        @endif
                    </a>
                @endforeach
                <div class="border-t border-slate-100">
                    <a href="{{ route('sites.create') }}" role="menuitem"
                        class="mt-1 flex items-center gap-2 rounded-xl px-3 py-2.5 text-sm font-semibold text-purple-700 hover:bg-purple-50">
                        <iconify-icon icon="lucide:plus" class="flex-shrink-0"></iconify-icon>
                        <span>Create site</span>
                    </a>
                </div>
            </div>
        </div>
    @endif
</div>

<nav class="flex-1 space-y-5 overflow-y-auto px-3 pb-4" aria-label="Primary navigation">
    {{-- Top-level nav --}}
    <div class="space-y-1 rounded-2xl border border-slate-200 bg-slate-50 p-1">
        @php($dashboardActive = request()->routeIs('dashboard'))
        <a href="{{ route('dashboard') }}" @if ($dashboardActive) aria-current="page" @endif
            class="{{ $navLinkBase }} {{ $dashboardActive ? $navLinkActive : $navLinkInactive }}">
            <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $dashboardActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
            <span class="{{ $navIconBase }} {{ $dashboardActive ? $navIconActive : $navIconInactive }}">
                <iconify-icon icon="lucide:layout-dashboard" class="text-lg"></iconify-icon>
            </span>
            <span class="truncate">Overview</span>
        </a>
        @php($sitesActive = request()->routeIs('sites.index') || request()->routeIs('sites.create'))
        <a href="{{ route('sites.index') }}" @if ($sitesActive) aria-current="page" @endif
            class="{{ $navLinkBase }} {{ $sitesActive ? $navLinkActive : $navLinkInactive }}">
            <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $sitesActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
            <span class="{{ $navIconBase }} {{ $sitesActive ? $navIconActive : $navIconInactive }}">
                <iconify-icon icon="lucide:globe" class="text-lg"></iconify-icon>
            </span>
            <span class="truncate">Sites</span>
        </a>
    </div>

    @if ($contextSite)
        {{-- Site-scoped nav --}}
        <div>
            <p class="{{ $sectionLabelClass }}">{{ $contextSite->slug }}</p>
            <div class="space-y-1">
                @foreach ($siteNav as $item)
                    <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif
                        class="{{ $navLinkBase }} {{ $item['active'] ? $navLinkActive : $navLinkInactive }}">
                        <span aria-hidden="true"
                            class="{{ $navMarkerBase }} {{ $item['active'] ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                        <span class="{{ $navIconBase }} {{ $item['active'] ? $navIconActive : $navIconInactive }}">
                            <iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon>
                        </span>
                        <span class="truncate">{{ $item['label'] }}</span>
                        @if (($item['badge'] ?? 0) > 0)
                            <span
                                class="ml-auto inline-flex min-w-5 items-center justify-center rounded-full bg-purple-100 px-1.5 py-0.5 text-[11px] font-bold leading-none text-purple-800 ring-1 ring-purple-200"
                                aria-label="{{ $item['badge'] }} updates found">{{ $item['badge'] }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
        </div>

        {{-- Lifna Pilot --}}
        <div>
            <div class="mb-2 flex items-center gap-2 px-3">
                <x-application-logo :showText="false" markClass="h-5 w-5 rounded-md shadow-none" />
                <p class="truncate text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400">Lifna Pilot</p>
            </div>
            <div class="space-y-1">
                @foreach ($pilotNav as $item)
                    <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif
                        class="{{ $navLinkBase }} {{ $item['active'] ? $navLinkActive : $navLinkInactive }}">
                        <span aria-hidden="true"
                            class="{{ $navMarkerBase }} {{ $item['active'] ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                        <span class="{{ $navIconBase }} {{ $item['active'] ? $navIconActive : $navIconInactive }}">
                            <iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon>
                        </span>
                        <span class="truncate">{{ $item['label'] }}</span>
                        @if (($item['badge'] ?? 0) > 0)
                            <span
                                class="ml-auto inline-flex min-w-5 items-center justify-center rounded-full bg-purple-100 px-1.5 py-0.5 text-[11px] font-bold leading-none text-purple-800 ring-1 ring-purple-200"
                                aria-label="{{ $item['badge'] }} updates found">{{ $item['badge'] }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Workspace --}}
    <div>
        <p class="{{ $sectionLabelClass }}">Workspace</p>
        <div class="space-y-1">
            @if (auth()->user()->isAgency())
                @php($agencyActive = request()->routeIs('agency.dashboard'))
                <a href="{{ route('agency.dashboard') }}" @if ($agencyActive) aria-current="page" @endif
                    class="{{ $navLinkBase }} {{ $agencyActive ? $navLinkActive : $navLinkInactive }}">
                    <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $agencyActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                    <span class="{{ $navIconBase }} {{ $agencyActive ? $navIconActive : $navIconInactive }}">
                        <iconify-icon icon="lucide:building-2" class="text-lg"></iconify-icon>
                    </span>
                    <span class="truncate">Clients</span>
                </a>
                @php($agencyTasksActive = request()->routeIs('agency.tasks.*'))
                <a href="{{ route('agency.tasks.index') }}" @if ($agencyTasksActive) aria-current="page" @endif
                    class="{{ $navLinkBase }} {{ $agencyTasksActive ? $navLinkActive : $navLinkInactive }}">
                    <span aria-hidden="true"
                        class="{{ $navMarkerBase }} {{ $agencyTasksActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                    <span class="{{ $navIconBase }} {{ $agencyTasksActive ? $navIconActive : $navIconInactive }}">
                        <iconify-icon icon="lucide:list-checks" class="text-lg"></iconify-icon>
                    </span>
                    <span class="truncate">Tasks</span>
                </a>
                <a href="{{ route('agency.dashboard') }}#markup" class="{{ $navLinkBase }} {{ $navLinkInactive }}">
                    <span aria-hidden="true" class="{{ $navMarkerBase }} opacity-0 group-hover:opacity-50"></span>
                    <span class="{{ $navIconBase }} {{ $navIconInactive }}">
                        <iconify-icon icon="lucide:tag" class="text-lg"></iconify-icon>
                    </span>
                    <span class="truncate">Billing &amp; markup</span>
                </a>
                <a href="{{ route('agency.dashboard') }}#payouts" class="{{ $navLinkBase }} {{ $navLinkInactive }}">
                    <span aria-hidden="true" class="{{ $navMarkerBase }} opacity-0 group-hover:opacity-50"></span>
                    <span class="{{ $navIconBase }} {{ $navIconInactive }}">
                        <iconify-icon icon="lucide:banknote" class="text-lg"></iconify-icon>
                    </span>
                    <span class="truncate">Payouts</span>
                </a>
            @endif
            @php($supportActive = request()->routeIs('support.*'))
            <a href="{{ route('support.index') }}" @if ($supportActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $supportActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $supportActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $supportActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:life-buoy" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Support</span>
            </a>
        </div>
    </div>

    @if (auth()->user()->isAdmin())
        <div>
            <p class="{{ $sectionLabelClass }}">Admin</p>
            @php($adminDashboardActive = request()->routeIs('admin.dashboard'))
            <a href="{{ route('admin.dashboard') }}" @if ($adminDashboardActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $adminDashboardActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true"
                    class="{{ $navMarkerBase }} {{ $adminDashboardActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $adminDashboardActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:shield" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Admin Panel</span>
            </a>
            @php($adminInterestActive = request()->routeIs('admin.interest'))
            <a href="{{ route('admin.interest') }}" @if ($adminInterestActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $adminInterestActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true"
                    class="{{ $navMarkerBase }} {{ $adminInterestActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $adminInterestActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:mail-plus" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Interest</span>
            </a>
        </div>
    @endif
</nav>

{{-- User block at bottom --}}
<div class="border-t border-slate-200 bg-slate-50 p-3">
    <a href="{{ route('account.show') }}"
        data-account-toggle
        class="group flex items-center gap-3 rounded-xl px-2 py-2 hover:bg-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
        <div class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-xl bg-purple-100 ring-1 ring-purple-200">
            <span class="text-sm font-semibold text-purple-700">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
        </div>
        <div data-account-details class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-slate-900 truncate">{{ auth()->user()->name }}</p>
            <p class="text-xs text-slate-500 truncate">{{ auth()->user()->email }}</p>
        </div>
        <iconify-icon icon="lucide:settings" class="flex-shrink-0 text-slate-400 transition-colors group-hover:text-slate-600"></iconify-icon>
    </a>
    <form method="POST" action="{{ route('logout') }}" class="mt-1">
        @csrf
        <button type="submit"
            class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-xs font-semibold text-slate-500 hover:bg-white hover:text-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
            <iconify-icon icon="lucide:log-out" class="text-sm"></iconify-icon>
            <span>Sign out</span>
        </button>
    </form>
</div>

<script>
    (function() {
        const sidebarPreferenceKey = 'lifna-sidebar-collapsed';

        const bindSidebarCollapse = () => {
            const desktopSidebar = document.getElementById('desktop-sidebar');
            if (!desktopSidebar) return;

            const setCollapsed = collapsed => {
                desktopSidebar.classList.toggle('sidebar-collapsed', collapsed);
                document.querySelectorAll('[data-sidebar-collapse]').forEach(button => {
                    button.setAttribute('aria-expanded', String(!collapsed));
                });
                document.querySelectorAll('[data-sidebar-expand-brand]').forEach(button => {
                    button.setAttribute('aria-expanded', String(!collapsed));
                });
                localStorage.setItem(sidebarPreferenceKey, String(collapsed));
            };

            setCollapsed(localStorage.getItem(sidebarPreferenceKey) === 'true');

            document.querySelectorAll('[data-sidebar-collapse], [data-sidebar-expand-brand]').forEach(button => {
                if (button.dataset.sidebarCollapseReady === 'true') return;

                button.addEventListener('click', () => {
                    setCollapsed(!desktopSidebar.classList.contains('sidebar-collapsed'));
                });
                button.dataset.sidebarCollapseReady = 'true';
            });
        };

        bindSidebarCollapse();

        const bindSwitchers = () => {
            document.querySelectorAll('[data-project-switcher]').forEach(switcher => {
                if (switcher.dataset.projectSwitcherReady === 'true') return;

                const toggle = switcher.querySelector('[data-project-toggle]');
                const menu = switcher.querySelector('[data-project-menu]');
                if (!toggle || !menu) return;

                const closeMenu = () => {
                    menu.classList.add('hidden');
                    toggle.setAttribute('aria-expanded', 'false');
                };

                const openMenu = () => {
                    menu.classList.remove('hidden');
                    toggle.setAttribute('aria-expanded', 'true');
                };

                toggle.addEventListener('click', e => {
                    e.stopPropagation();
                    menu.classList.contains('hidden') ? openMenu() : closeMenu();
                });

                switcher.addEventListener('keydown', e => {
                    if (e.key === 'Escape') {
                        closeMenu();
                        toggle.focus();
                    }
                });

                switcher.dataset.projectSwitcherReady = 'true';
            });
        };

        bindSwitchers();

        if (window.lifnaProjectSwitcherDocumentReady) return;
        window.lifnaProjectSwitcherDocumentReady = true;

        document.addEventListener('click', e => {
            document.querySelectorAll('[data-project-switcher]').forEach(switcher => {
                if (switcher.contains(e.target)) return;

                const toggle = switcher.querySelector('[data-project-toggle]');
                const menu = switcher.querySelector('[data-project-menu]');
                menu?.classList.add('hidden');
                toggle?.setAttribute('aria-expanded', 'false');
            });
        });

        document.addEventListener('keydown', e => {
            if (e.key !== 'Escape') return;

            document.querySelectorAll('[data-project-switcher]').forEach(switcher => {
                const toggle = switcher.querySelector('[data-project-toggle]');
                const menu = switcher.querySelector('[data-project-menu]');
                menu?.classList.add('hidden');
                toggle?.setAttribute('aria-expanded', 'false');
            });
        });
    })();
</script>
