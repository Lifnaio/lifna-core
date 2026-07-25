@props(['userSites', 'contextSite', 'siteNav'])

@php
    $navLinkBase =
        'group relative flex min-h-10 items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300';
    $navLinkActive = 'bg-white/[0.08] text-white ring-1 ring-white/10';
    $navLinkInactive = 'text-slate-300 hover:bg-white/[0.06] hover:text-white';
    $navIconBase = 'flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg transition-colors';
    $navIconActive = 'bg-purple-500/25 text-purple-100';
    $navIconInactive = 'text-slate-400 group-hover:bg-white/[0.07] group-hover:text-white';
    $navMarkerBase = 'absolute left-0 top-2 bottom-2 w-1 rounded-r-full bg-purple-300 transition-opacity';
    $sectionLabelClass = 'px-3 mb-2 truncate text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-500';
@endphp

{{-- Logo + project switcher --}}
<div class="px-4 pt-5 pb-3">
    <div class="flex items-center justify-between gap-3 px-2">
        <a href="{{ route('dashboard') }}"
            class="flex items-center gap-2 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-purple-300">
            <x-application-logo markClass="w-9 h-9 rounded-lg" textClass="text-xl font-extrabold text-white" />
        </a>
        <button type="button" data-sidebar-close
            class="lg:hidden flex h-9 w-9 items-center justify-center rounded-lg text-slate-400 hover:bg-white/[0.06] hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300"
            aria-label="Close navigation">
            <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
        </button>
    </div>

    @if ($contextSite)
        <div class="relative mt-5" data-project-switcher>
            <button type="button" data-project-toggle aria-haspopup="menu" aria-expanded="false"
                class="group w-full flex items-center gap-3 rounded-xl bg-white/[0.06] px-3 py-3 text-left ring-1 ring-white/10 hover:bg-white/[0.09] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-500/20 text-purple-100">
                    <iconify-icon icon="lucide:folder-kanban" class="text-lg"></iconify-icon>
                </span>
                <div class="min-w-0 flex-1">
                    <p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-slate-400">Project</p>
                    <p class="truncate text-sm font-semibold text-white">{{ $contextSite->name }}</p>
                </div>
                <iconify-icon icon="lucide:chevrons-up-down" class="flex-shrink-0 text-slate-400 transition-colors group-hover:text-white"></iconify-icon>
            </button>
            <div data-project-menu role="menu" aria-label="Switch project"
                class="absolute left-0 right-0 z-30 mt-2 hidden max-h-72 overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-xl shadow-slate-950/20">
                @foreach ($userSites as $s)
                    @php($isCurrentProject = $s->id === $contextSite->id)
                    <a href="{{ route('sites.show', $s->slug) }}" role="menuitem"
                        class="flex items-center gap-2 px-3 py-2.5 text-sm transition-colors {{ $isCurrentProject ? 'bg-purple-50 font-semibold text-purple-800' : 'text-slate-700 hover:bg-slate-50' }}">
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
                        class="flex items-center gap-2 px-3 py-2.5 text-sm font-semibold text-purple-700 hover:bg-purple-50">
                        <iconify-icon icon="lucide:plus" class="flex-shrink-0"></iconify-icon>
                        <span>Create site</span>
                    </a>
                </div>
            </div>
        </div>
    @endif
</div>

<nav class="flex-1 space-y-6 overflow-y-auto px-3 pb-4" aria-label="Primary navigation">
    {{-- Top-level nav --}}
    <div class="space-y-1">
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
                                class="ml-auto inline-flex min-w-5 items-center justify-center rounded-full bg-purple-500 px-1.5 py-0.5 text-[11px] font-bold leading-none text-white ring-1 ring-white/15"
                                aria-label="{{ $item['badge'] }} update{{ $item['badge'] === 1 ? '' : 's' }} found">{{ $item['badge'] }}</span>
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
<div class="border-t border-white/10 p-3">
    <a href="{{ route('account.show') }}"
        class="group flex items-center gap-3 rounded-xl px-2 py-2 hover:bg-white/[0.06] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
        <div class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full bg-purple-500/20 ring-1 ring-white/10">
            <span class="text-sm font-semibold text-purple-100">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
        </div>
        <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-white truncate">{{ auth()->user()->name }}</p>
            <p class="text-xs text-slate-400 truncate">{{ auth()->user()->email }}</p>
        </div>
        <iconify-icon icon="lucide:settings" class="flex-shrink-0 text-slate-500 transition-colors group-hover:text-slate-300"></iconify-icon>
    </a>
    <form method="POST" action="{{ route('logout') }}" class="mt-1">
        @csrf
        <button type="submit"
            class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-xs font-medium text-slate-400 hover:bg-white/[0.06] hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
            <iconify-icon icon="lucide:log-out" class="text-sm"></iconify-icon>
            <span>Sign out</span>
        </button>
    </form>
</div>

<script>
    (function() {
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
