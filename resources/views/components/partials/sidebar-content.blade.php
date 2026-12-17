@props(['userSites', 'contextSite', 'siteNav', 'pilotNav' => []])

@php
    $navLinkBase =
        'group relative flex min-h-0 items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300';
    $navLinkActive = 'bg-purple-100/90 text-purple-700';
    $navLinkInactive = 'text-slate-900 hover:bg-white/70';
    $navIconBase = 'flex h-6 w-6 flex-shrink-0 items-center justify-center transition-colors';
    $navIconActive = 'text-purple-700';
    $navIconInactive = 'text-slate-800';
    $navMarkerBase = 'hidden';
    $sectionLabelClass = 'px-3 mb-2 truncate text-xs font-medium uppercase tracking-wide text-slate-500';
    $siteStatusTone = match ($contextSite?->status) {
        'active' => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        'provisioning' => 'bg-sky-50 text-sky-700 ring-sky-200',
        'failed' => 'bg-red-50 text-red-700 ring-red-200',
        'billing_required' => 'bg-amber-50 text-amber-700 ring-amber-200',
        default => 'bg-slate-100 text-slate-600 ring-slate-200',
    };
    $workspaceNav = [
        [
            'label' => 'Members',
            'icon' => 'lucide:users',
            'href' => route('workspace.members'),
            'active' => request()->routeIs('workspace.members', 'teams.show', 'teams.create'),
        ],
        [
            'label' => 'Usage and spend',
            'icon' => 'lucide:chart-column',
            'href' => route('workspace.usage'),
            'active' => request()->routeIs('workspace.usage'),
        ],
        [
            'label' => 'Billing',
            'icon' => 'lucide:credit-card',
            'href' => route('workspace.billing'),
            'active' => request()->routeIs('workspace.billing'),
        ],
        [
            'label' => 'Integrations',
            'icon' => 'lucide:plug',
            'href' => route('account.show') . '#integrations',
            'active' => false,
        ],
    ];
    if (config('lifna.pod.enabled')) {
        $workspaceNav[] = [
            'label' => 'Hosting',
            'icon' => 'lucide:server',
            'href' => route('servers.index'),
            'active' => request()->routeIs('servers.*'),
        ];
    }
    if (auth()->user()->isAgency()) {
        array_push(
            $workspaceNav,
            ['label' => 'Clients', 'icon' => 'lucide:building-2', 'href' => route('agency.dashboard'), 'active' => request()->routeIs('agency.dashboard')],
            ['label' => 'Tasks', 'icon' => 'lucide:list-checks', 'href' => route('agency.tasks.index'), 'active' => request()->routeIs('agency.tasks.*')],
            ['label' => 'Agency markup', 'icon' => 'lucide:tag', 'href' => route('agency.dashboard') . '#markup', 'active' => false],
            ['label' => 'Payouts', 'icon' => 'lucide:banknote', 'href' => route('agency.dashboard') . '#payouts', 'active' => false],
        );
    }
    $supportActive = request()->routeIs('support.*');
@endphp

{{-- Logo + project switcher --}}
<div class="px-2 pt-2 pb-2">
    <div data-sidebar-header class="grid grid-cols-[minmax(0,1fr)_32px] items-center gap-1 px-1 pb-2">
        <a href="{{ route('dashboard') }}" data-sidebar-brand
            class="flex min-w-0 items-center gap-2 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-purple-300">
            <x-application-logo markClass="h-7 w-7 rounded-lg" textClass="text-xl font-semibold tracking-tight text-slate-950" />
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
            class="flex h-10 w-10 items-center justify-center rounded-lg text-slate-400 transition-colors hover:bg-white hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600"
            aria-label="Collapse sidebar" aria-controls="desktop-sidebar" aria-expanded="true">
            <iconify-icon icon="lucide:panel-left-close" class="text-xl"></iconify-icon>
        </button>
        <button type="button" data-sidebar-close
            class="hidden h-9 w-9 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300"
            aria-label="Close navigation">
            <iconify-icon icon="lucide:x" class="text-xl"></iconify-icon>
        </button>
    </div>

    @php
        $sidebarTeams = auth()->user()->teams()->orderBy('name')->get();
        $sidebarCurrentTeam = app(\App\Services\CurrentTeam::class)->for(auth()->user());
    @endphp
    <div class="relative mb-2" data-project-switcher data-team-switcher>
        <button type="button" data-project-toggle aria-haspopup="menu" aria-expanded="false" title="Switch team"
            class="group w-full rounded-lg px-2 py-1.5 text-left transition-colors hover:bg-white/70 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
            <span class="flex items-center gap-2">
                <span class="flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-md bg-slate-900 text-[11px] font-bold text-white">
                    {{ strtoupper(substr($sidebarCurrentTeam?->name ?? auth()->user()->name, 0, 1)) }}
                </span>
                <span class="min-w-0 flex-1">
                    <span data-site-switcher-label
                        class="block truncate text-xs font-semibold text-slate-800">{{ $sidebarCurrentTeam?->name ?? 'Personal' }}</span>
                </span>
                <iconify-icon icon="lucide:chevrons-up-down" class="flex-shrink-0 text-slate-400"></iconify-icon>
            </span>
        </button>
        <div data-project-menu role="menu" aria-label="Switch team"
            class="absolute left-0 right-0 z-40 mt-1 hidden max-h-80 overflow-y-auto rounded-2xl border border-slate-200 bg-white p-1 shadow-xl shadow-slate-950/20">
            <p class="px-3 pb-1 pt-2 text-[11px] font-medium uppercase tracking-wide text-slate-400">Teams</p>
            <form method="POST" action="{{ route('teams.switch') }}">
                @csrf
                <button type="submit" role="menuitem"
                    class="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-left text-sm {{ $sidebarCurrentTeam ? 'text-slate-700 hover:bg-slate-50' : 'bg-purple-50 font-semibold text-purple-800' }}">
                    <iconify-icon icon="lucide:user-round"
                        class="flex-shrink-0 text-base {{ $sidebarCurrentTeam ? 'text-slate-400' : 'text-purple-600' }}"></iconify-icon>
                    <span class="truncate">Personal</span>
                    @unless ($sidebarCurrentTeam)
                        <iconify-icon icon="lucide:check" class="ml-auto text-purple-700"></iconify-icon>
                    @endunless
                </button>
            </form>
            @foreach ($sidebarTeams as $sidebarTeam)
                @php($isCurrentTeam = $sidebarCurrentTeam?->id === $sidebarTeam->id)
                <form method="POST" action="{{ route('teams.switch', $sidebarTeam) }}">
                    @csrf
                    <button type="submit" role="menuitem"
                        class="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-left text-sm {{ $isCurrentTeam ? 'bg-purple-50 font-semibold text-purple-800' : 'text-slate-700 hover:bg-slate-50' }}">
                        <iconify-icon icon="lucide:users"
                            class="flex-shrink-0 text-base {{ $isCurrentTeam ? 'text-purple-600' : 'text-slate-400' }}"></iconify-icon>
                        <span class="truncate">{{ $sidebarTeam->name }}</span>
                        <span class="ml-auto flex-shrink-0 text-[11px] text-slate-400">{{ $sidebarTeam->membership->role->label() }}</span>
                        @if ($isCurrentTeam)
                            <iconify-icon icon="lucide:check" class="text-purple-700"></iconify-icon>
                        @endif
                    </button>
                </form>
            @endforeach
            <div class="mt-1 border-t border-slate-100 pt-1">
                @if ($sidebarCurrentTeam)
                    <a href="{{ route('teams.show', $sidebarCurrentTeam) }}" role="menuitem"
                        class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">
                        <iconify-icon icon="lucide:settings" class="flex-shrink-0 text-slate-400"></iconify-icon>
                        <span>Team settings and members</span>
                    </a>
                @endif
                <a href="{{ route('teams.create') }}" role="menuitem"
                    class="flex items-center gap-2 rounded-xl px-3 py-2 text-sm font-semibold text-purple-700 hover:bg-purple-50">
                    <iconify-icon icon="lucide:plus" class="flex-shrink-0"></iconify-icon>
                    <span>Create team</span>
                </a>
            </div>
        </div>
    </div>

    @if ($contextSite)
        <div class="relative" data-project-switcher>
            <button type="button" data-project-toggle aria-haspopup="menu" aria-expanded="false"
                class="group w-full rounded-lg border border-slate-200 bg-white px-2 py-2 text-left shadow-sm transition-colors hover:border-purple-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
                <span class="flex items-center gap-2">
                    <span class="flex h-6 w-6 flex-shrink-0 items-center justify-center text-slate-500">
                        <iconify-icon icon="lucide:folder" class="text-base"></iconify-icon>
                    </span>
                    <span class="min-w-0 flex-1">
                        <span data-site-switcher-label class="block truncate text-sm font-medium text-slate-800">{{ $contextSite->name }}</span>
                    </span>
                    <iconify-icon icon="lucide:chevrons-up-down" class="flex-shrink-0 text-slate-400"></iconify-icon>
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
                        <span class="ml-auto flex flex-shrink-0 items-center gap-1">
                            @if ($s->open_pilot_tasks_count > 0)
                                <span data-switcher-security
                                    title="{{ $s->open_pilot_tasks_count }} security {{ \Illuminate\Support\Str::plural('update', $s->open_pilot_tasks_count) }} open"
                                    class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-amber-100 text-amber-700">
                                    <iconify-icon icon="lucide:shield-alert" class="text-xs" aria-hidden="true"></iconify-icon>
                                    <span class="sr-only">{{ $s->open_pilot_tasks_count }} security
                                        {{ \Illuminate\Support\Str::plural('update', $s->open_pilot_tasks_count) }} open</span>
                                </span>
                            @endif
                            @if ($s->queued_deployments_count > 0)
                                <span data-switcher-deploy title="Deploy ready"
                                    class="inline-flex h-5 w-5 items-center justify-center rounded-full bg-purple-700 text-white">
                                    <iconify-icon icon="lucide:rocket" class="text-xs" aria-hidden="true"></iconify-icon>
                                    <span class="sr-only">Deploy ready</span>
                                </span>
                            @endif
                            @if ($isCurrentProject)
                                <iconify-icon icon="lucide:check" class="text-purple-700"></iconify-icon>
                            @endif
                        </span>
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

<nav class="flex-1 space-y-5 overflow-y-auto px-3 py-5" aria-label="Primary navigation">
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
                            @if (($item['badgeTone'] ?? null) === 'deploy')
                                <span data-nav-deploy-ready title="{{ $item['badgeLabel'] }}"
                                    class="ml-auto inline-flex items-center gap-1 rounded-full bg-purple-700 px-1.5 py-0.5 text-[11px] font-bold leading-none text-white"
                                    aria-label="{{ $item['badgeLabel'] }}">
                                    <iconify-icon icon="lucide:rocket" class="text-[11px]"></iconify-icon>{{ $item['badge'] }}
                                </span>
                            @else
                                <span
                                    class="ml-auto inline-flex min-w-5 items-center justify-center rounded-full bg-purple-100 px-1.5 py-0.5 text-[11px] font-bold leading-none text-purple-800 ring-1 ring-purple-200"
                                    aria-label="{{ $item['badgeLabel'] ?? $item['badge'] . ' updates found' }}">{{ $item['badge'] }}</span>
                            @endif
                        @endif
                    </a>
                @endforeach
                @foreach ($pilotNav as $item)
                    <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif
                        title="{{ $item['badge'] > 0 ? $item['label'] . ': ' . $item['badgeLabel'] : $item['label'] }}"
                        class="{{ $navLinkBase }} {{ $item['active'] ? $navLinkActive : $navLinkInactive }}">
                        <span class="{{ $navIconBase }} {{ $item['active'] ? $navIconActive : $navIconInactive }}">
                            <iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon>
                        </span>
                        <span class="truncate">{{ $item['label'] }}</span>
                        @if ($item['badge'] > 0)
                            <span data-nav-badge data-severity="{{ $item['severity'] ?? 'unrated' }}"
                                class="ml-auto inline-flex h-5 min-w-5 flex-shrink-0 items-center justify-center rounded-full px-1.5 text-[11px] font-bold leading-none shadow-sm {{ $item['badgeTone'] }}"
                                aria-label="{{ $item['badgeLabel'] }}">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</span>
                        @endif
                    </a>
                @endforeach
                @can('update', $contextSite)
                    @php($exportActive = request()->routeIs('exports.create', 'exports.store'))
                    <a href="{{ route('exports.create', $contextSite->slug) }}" @if ($exportActive) aria-current="page" @endif
                        class="{{ $navLinkBase }} {{ $exportActive ? $navLinkActive : $navLinkInactive }}">
                        <span class="{{ $navIconBase }} {{ $exportActive ? $navIconActive : $navIconInactive }}">
                            <iconify-icon icon="lucide:download" class="text-lg"></iconify-icon>
                        </span>
                        <span class="truncate">Export</span>
                    </a>
                @endcan
            </div>
        </div>

    @endif

    {{-- Workspace: scoped to the team picked in the switcher above --}}
    <div data-workspace-nav>
        <p class="{{ $sectionLabelClass }}">Workspace</p>
        <div class="space-y-1">
            @foreach ($workspaceNav as $item)
                <a href="{{ $item['href'] }}" @if ($item['active']) aria-current="page" @endif
                    class="{{ $navLinkBase }} {{ $item['active'] ? $navLinkActive : $navLinkInactive }}">
                    <span class="{{ $navIconBase }} {{ $item['active'] ? $navIconActive : $navIconInactive }}">
                        <iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon>
                    </span>
                    <span class="truncate">{{ $item['label'] }}</span>
                </a>
            @endforeach
        </div>
        <div class="mt-5">
            <a href="{{ route('support.index') }}" @if ($supportActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $supportActive ? $navLinkActive : $navLinkInactive }}">
                <span class="{{ $navIconBase }} {{ $supportActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:life-buoy" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Help and support</span>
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
            @php($adminUsersActive = request()->routeIs('admin.users*'))
            <a href="{{ route('admin.users') }}" @if ($adminUsersActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $adminUsersActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $adminUsersActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $adminUsersActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:users" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Users</span>
            </a>
            @php($adminServersActive = request()->routeIs('admin.servers*'))
            <a href="{{ route('admin.servers') }}" @if ($adminServersActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $adminServersActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true"
                    class="{{ $navMarkerBase }} {{ $adminServersActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $adminServersActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:server" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Servers</span>
                @php($serverOrders = \App\Models\Server::awaitingApproval()->count())
                @if ($serverOrders > 0)
                    <span data-nav-server-orders
                        class="ml-auto inline-flex h-5 min-w-5 flex-shrink-0 items-center justify-center rounded-full bg-purple-600 px-1.5 text-[11px] font-bold leading-none text-white shadow-sm"
                        aria-label="{{ $serverOrders }} server {{ \Illuminate\Support\Str::plural('order', $serverOrders) }} to approve">{{ $serverOrders }}</span>
                @endif
            </a>
            @php($adminRevenueActive = request()->routeIs('admin.revenue*'))
            <a href="{{ route('admin.revenue') }}" @if ($adminRevenueActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $adminRevenueActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true"
                    class="{{ $navMarkerBase }} {{ $adminRevenueActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $adminRevenueActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:pound-sterling" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Revenue</span>
            </a>
            @php($adminDealsActive = request()->routeIs('admin.billing-deals*'))
            <a href="{{ route('admin.billing-deals') }}" @if ($adminDealsActive) aria-current="page" @endif
                class="{{ $navLinkBase }} {{ $adminDealsActive ? $navLinkActive : $navLinkInactive }}">
                <span aria-hidden="true" class="{{ $navMarkerBase }} {{ $adminDealsActive ? 'opacity-100' : 'opacity-0 group-hover:opacity-50' }}"></span>
                <span class="{{ $navIconBase }} {{ $adminDealsActive ? $navIconActive : $navIconInactive }}">
                    <iconify-icon icon="lucide:badge-percent" class="text-lg"></iconify-icon>
                </span>
                <span class="truncate">Billing deals</span>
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
<div data-account-block class="relative border-t border-slate-200/80 bg-transparent p-3">
    <div data-account-row class="flex items-center gap-1">
        <a href="{{ route('account.show') }}" data-account-toggle
            class="group flex min-w-0 flex-1 items-center gap-3 rounded-xl px-2 py-2 hover:bg-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-300">
            <div data-account-avatar class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-xl bg-purple-100 ring-1 ring-purple-200">
                <span class="text-sm font-semibold text-purple-700">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
            </div>
            <div data-account-details class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-slate-900 truncate">{{ auth()->user()->name }}</p>
                <p class="text-xs text-slate-500 truncate">{{ auth()->user()->email }}</p>
            </div>
        </a>
        <button type="button" data-account-options aria-expanded="false" aria-controls="account-quick-links"
            class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-purple-100 hover:text-purple-700 aria-expanded:bg-purple-100 aria-expanded:text-purple-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-purple-300"
            aria-label="Account options"><iconify-icon icon="lucide:ellipsis" class="text-xl"></iconify-icon></button>
    </div>
    <div id="account-quick-links" data-account-menu
        class="absolute bottom-[calc(100%+0.5rem)] right-3 z-40 hidden w-44 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl shadow-slate-900/15">
        <a href="{{ route('account.show') }}"
            class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"><iconify-icon
                icon="lucide:user-round"></iconify-icon>Account</a>
        <a href="{{ route('support.index') }}"
            class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"><iconify-icon
                icon="lucide:life-buoy"></iconify-icon>Support</a>
        <form method="POST" action="{{ route('logout') }}" class="border-t border-slate-100 pt-1">
            @csrf
            <button type="submit"
                class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium text-red-600 hover:bg-red-50"><iconify-icon
                    icon="lucide:log-out"></iconify-icon>Sign out</button>
        </form>
    </div>
    @if (filled(config('lifna.app_version')))
        <a href="{{ config('lifna.app_version_url') ?: '#' }}" target="_blank" rel="noopener" title="Release notes" data-sidebar-label data-app-version
            class="mt-1 block px-2 text-[11px] font-medium text-slate-400 hover:text-purple-700">Lifna
            {{ config('lifna.app_version') }}</a>
    @endif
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

        document.querySelectorAll('[data-account-options]').forEach(button => {
            if (button.dataset.accountMenuReady === 'true') return;
            const menu = button.closest('[data-account-block]')?.querySelector('[data-account-menu]');
            if (!menu) return;
            button.addEventListener('click', () => {
                const isOpen = !menu.classList.contains('hidden');
                menu.classList.toggle('hidden', isOpen);
                button.setAttribute('aria-expanded', String(!isOpen));
            });
            button.dataset.accountMenuReady = 'true';
        });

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
