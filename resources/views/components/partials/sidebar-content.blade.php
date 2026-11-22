@props(['userSites', 'contextSite', 'siteNav'])

@php
    $navLinkBase =
        'group relative flex h-11 w-full items-center gap-3 rounded-lg px-2.5 text-left text-[14px] transition-colors duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600';
    $navLinkActive = 'bg-[#f5f3ff] font-medium text-[#5b21b6]';
    $navLinkInactive = 'font-medium text-[#475569] hover:bg-white/70 hover:text-[#1f2937]';
    $navIconBase = 'flex h-5 w-5 flex-shrink-0 items-center justify-center transition-colors';
    $navIconActive = 'text-[#6d28d9]';
    $navIconInactive = 'text-[#64748b] group-hover:text-[#475569]';
    $navMarkerBase = 'hidden';
    $sectionLabelClass = 'px-2.5 pb-1.5 pt-5 text-[12px] font-semibold uppercase tracking-[0.08em] text-[#64748b]';
@endphp

{{-- Logo + project switcher --}}
<div class="px-3 pt-4 pb-2">
    <div data-sidebar-header class="grid grid-cols-[minmax(0,1fr)_40px] items-center gap-1 px-1 pb-4">
        <div data-sidebar-brand-area class="min-w-0">
            <a href="{{ route('dashboard') }}"
                data-sidebar-brand class="flex min-w-0 items-center gap-2 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500">
                <x-application-logo markClass="w-8 h-8 rounded-lg" textClass="text-lg font-bold tracking-[-0.03em] text-slate-900" />
            </a>
        </div>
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
            aria-label="Collapse navigation" aria-controls="desktop-sidebar" aria-expanded="true">
            <iconify-icon icon="lucide:panel-left-close" class="text-xl"></iconify-icon>
        </button>
        <button type="button" data-sidebar-close
            class="lg:hidden flex h-9 w-9 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500"
            aria-label="Close navigation">
            <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
        </button>
    </div>

    @if ($contextSite)
        <div class="relative px-1" data-project-switcher>
            <button type="button" data-project-toggle aria-haspopup="menu" aria-expanded="false"
                title="{{ $contextSite->name }}" class="group flex h-11 w-full items-center gap-3 rounded-xl border border-[#e2e8f0] bg-white px-3 text-left text-[14px] font-medium text-[#1f2937] transition-colors hover:border-[#e9d5ff] hover:bg-[#f5f3ff] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600">
                <iconify-icon icon="lucide:folder" class="flex-shrink-0 text-xl text-[#475569]"></iconify-icon>
                <span data-site-switcher-label class="min-w-0 flex-1 truncate">{{ $contextSite->name }}</span>
                <iconify-icon data-site-switcher-chevron icon="lucide:chevrons-up-down" class="ml-auto flex-shrink-0 text-base text-[#64748b]"></iconify-icon>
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

<nav class="flex-1 overflow-y-auto px-3 pb-4" aria-label="Primary navigation">
    {{-- Top-level nav --}}
    <div class="space-y-1">
        <p data-sidebar-heading class="{{ $sectionLabelClass }}">Workspace</p>
        @php($dashboardActive = request()->routeIs('dashboard'))
        <a href="{{ route('dashboard') }}" @if ($dashboardActive) aria-current="page" @endif
            data-sidebar-link title="Overview" class="{{ $navLinkBase }} {{ $dashboardActive ? $navLinkActive : $navLinkInactive }}">
            <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $dashboardActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
            <span class="{{ $navIconBase }} {{ $dashboardActive ? $navIconActive : $navIconInactive }}">
                <iconify-icon icon="lucide:layout-dashboard" class="text-lg"></iconify-icon>
            </span>
            <span data-sidebar-label class="truncate">Overview</span>
        </a>
        @php($sitesActive = request()->routeIs('sites.index') || request()->routeIs('sites.create'))
        <a href="{{ route('sites.index') }}" @if ($sitesActive) aria-current="page" @endif
            data-sidebar-link title="Sites" class="{{ $navLinkBase }} {{ $sitesActive ? $navLinkActive : $navLinkInactive }}">
            <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $sitesActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
            <span class="{{ $navIconBase }} {{ $sitesActive ? $navIconActive : $navIconInactive }}">
                <iconify-icon icon="lucide:globe" class="text-lg"></iconify-icon>
            </span>
            <span data-sidebar-label class="truncate">Sites</span>
        </a>
        @if ($contextSite)
            @php($tasksItem = collect($siteNav)->firstWhere('label', 'Tasks'))
            @if ($tasksItem)
                <a href="{{ $tasksItem['href'] }}" @if ($tasksItem['active']) aria-current="page" @endif data-sidebar-link title="Tasks"
                    class="{{ $navLinkBase }} {{ $tasksItem['active'] ? $navLinkActive : $navLinkInactive }}">
                    <span aria-hidden="true" class="{{ $navMarkerBase }}"></span>
                    <span class="{{ $navIconBase }} {{ $tasksItem['active'] ? $navIconActive : $navIconInactive }}"><iconify-icon icon="{{ $tasksItem['icon'] }}" class="text-lg"></iconify-icon></span>
                    <span data-sidebar-label class="truncate">AI development</span>
                </a>
            @endif
            @php($deploymentsItem = collect($siteNav)->firstWhere('label', 'Deployments'))
            @if ($deploymentsItem)
                <a href="{{ $deploymentsItem['href'] }}" @if ($deploymentsItem['active']) aria-current="page" @endif data-sidebar-link title="Deployments"
                    class="{{ $navLinkBase }} {{ $deploymentsItem['active'] ? $navLinkActive : $navLinkInactive }}">
                    <span aria-hidden="true" class="{{ $navMarkerBase }}"></span>
                    <span class="{{ $navIconBase }} {{ $deploymentsItem['active'] ? $navIconActive : $navIconInactive }}"><iconify-icon icon="{{ $deploymentsItem['icon'] }}" class="text-lg"></iconify-icon></span>
                    <span data-sidebar-label class="truncate">Deployments</span>
                </a>
            @endif
        @endif
    </div>

    @if ($contextSite)
        {{-- Site-scoped nav --}}
        <div class="space-y-1">
            @php($siteNavByLabel = collect($siteNav)->keyBy('label'))
            <p data-sidebar-heading class="{{ $sectionLabelClass }}">Hosting</p>
            <div class="space-y-1">
                @foreach (['Environments', 'Security updates', 'Env variables'] as $label)
                    @php($item = $siteNavByLabel->get($label))
                    @if ($item)
                    <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif
                        data-sidebar-link title="{{ $item['label'] }}" class="{{ $navLinkBase }} {{ $item['active'] ? $navLinkActive : $navLinkInactive }}">
                        <span aria-hidden="true"
                            class="{{ $navMarkerBase }} {{ $item['active'] ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                        <span class="{{ $navIconBase }} {{ $item['active'] ? $navIconActive : $navIconInactive }}">
                            <iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon>
                        </span>
                        <span data-sidebar-label class="truncate">{{ $item['label'] === 'Security updates' ? 'Security' : $item['label'] }}</span>
                        @if (($item['badge'] ?? 0) > 0)
                            <span
                                class="ml-auto inline-flex min-w-5 items-center justify-center rounded-full bg-purple-500 px-1.5 py-0.5 text-[11px] font-bold leading-none text-white ring-1 ring-white/15"
                                aria-label="{{ $item['badge'] }} update{{ $item['badge'] === 1 ? '' : 's' }} found">{{ $item['badge'] }}</span>
                        @endif
                    </a>
                    @endif
                @endforeach
            </div>
            <p data-sidebar-heading class="{{ $sectionLabelClass }}">Workspace settings</p>
            <div class="space-y-1">
                @foreach (['Usage'] as $label)
                    @php($item = $siteNavByLabel->get($label))
                    @if ($item)
                    <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif data-sidebar-link title="{{ $item['label'] }}"
                        class="{{ $navLinkBase }} {{ $item['active'] ? $navLinkActive : $navLinkInactive }}">
                        <span aria-hidden="true" class="{{ $navMarkerBase }}"></span>
                        <span class="{{ $navIconBase }} {{ $item['active'] ? $navIconActive : $navIconInactive }}">
                            <iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon>
                        </span>
                        <span data-sidebar-label class="truncate">Usage &amp; billing</span>
                        @if (($item['badge'] ?? 0) > 0)
                            <span data-sidebar-label class="ml-auto inline-flex min-w-5 items-center justify-center rounded-full bg-purple-600 px-1.5 py-0.5 text-[11px] font-bold leading-none text-white" aria-label="{{ $item['badge'] }} update{{ $item['badge'] === 1 ? '' : 's' }} found">{{ $item['badge'] }}</span>
                        @endif
                    </a>
                    @endif
                @endforeach
            </div>
            <p data-sidebar-heading class="{{ $sectionLabelClass }}">Manage</p>
            <div class="space-y-1">
                @php($item = $siteNavByLabel->get('Settings'))
                @if ($item)
                <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif data-sidebar-link title="{{ $item['label'] }}"
                    class="{{ $navLinkBase }} {{ $item['active'] ? $navLinkActive : $navLinkInactive }}">
                    <span aria-hidden="true" class="{{ $navMarkerBase }}"></span>
                    <span class="{{ $navIconBase }} {{ $item['active'] ? $navIconActive : $navIconInactive }}"><iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon></span>
                    <span data-sidebar-label class="truncate">{{ $item['label'] }}</span>
                </a>
                @endif
            </div>
        </div>
    @endif

    {{-- Workspace --}}
    <div>
        @unless ($contextSite)
            <p data-sidebar-heading class="{{ $sectionLabelClass }}">Manage</p>
        @endunless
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
                data-sidebar-link title="Support" class="{{ $navLinkBase }} {{ $supportActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $supportActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $supportActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:life-buoy" class="text-lg"></iconify-icon>
                </span>
                <span data-sidebar-label class="truncate">Support</span>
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
<div class="border-t border-slate-200 px-3 py-3">
    <details class="group relative" data-account-menu>
        <summary data-account-toggle title="{{ auth()->user()->name }}" class="flex h-11 cursor-pointer list-none items-center gap-2.5 rounded-lg px-2.5 text-left text-[13px] text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600">
        <div class="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-full bg-[#f5f3ff]">
            <span class="text-xs font-normal text-purple-800">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
        </div>
        <div data-account-details class="min-w-0 flex-1">
            <p class="truncate text-[13px] font-medium text-slate-700">{{ auth()->user()->name }}</p>
            <p class="truncate text-[11px] text-slate-500">{{ auth()->user()->email }}</p>
        </div>
        <iconify-icon data-account-details icon="lucide:more-horizontal" class="text-base text-slate-400"></iconify-icon>
        </summary>
        <div class="absolute bottom-full left-0 z-30 mb-2 w-52 rounded-lg border border-slate-200 bg-white p-1 shadow-lg shadow-slate-900/10">
            <a href="{{ route('account.show') }}" class="flex items-center gap-2 rounded-md px-2.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50">
                <iconify-icon icon="lucide:settings" class="text-sm text-slate-400"></iconify-icon>
                <span>Account settings</span>
            </a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50">
                    <iconify-icon icon="lucide:log-out" class="text-sm text-slate-400"></iconify-icon>
                    <span>Sign out</span>
                </button>
            </form>
        </div>
    </details>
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
                    button.setAttribute('aria-label', collapsed ? 'Expand navigation' : 'Collapse navigation');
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
