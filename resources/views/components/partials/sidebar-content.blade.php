@props(['userSites', 'contextSite', 'siteNav'])
{{-- Logo + project switcher --}}
<div class="px-4 pt-5 pb-3">
    <a href="{{ route('dashboard') }}" class="flex items-center gap-2 px-2">
        <x-application-logo markClass="w-9 h-9 rounded-lg" textClass="text-xl font-extrabold text-white" />
    </a>

    @if ($contextSite)
        <div class="mt-5 relative" data-project-switcher>
            <button type="button" data-project-toggle
                class="w-full flex items-center justify-between gap-2 px-3 py-2 rounded-2xl bg-white/5 hover:bg-white/10 border border-white/10 text-left">
                <div class="min-w-0">
                    <p class="text-[10px] uppercase tracking-wider text-slate-400 font-medium">Project</p>
                    <p class="text-sm font-semibold text-white truncate">{{ $contextSite->name }}</p>
                </div>
                <iconify-icon icon="lucide:chevrons-up-down" class="text-slate-400"></iconify-icon>
            </button>
            <div data-project-menu
                class="hidden absolute left-0 right-0 mt-1 bg-white rounded-2xl border border-slate-200 shadow-lg z-30 max-h-72 overflow-y-auto">
                @foreach ($userSites as $s)
                    <a href="{{ route('sites.show', $s->slug) }}"
                        class="flex items-center gap-2 px-3 py-2 text-sm hover:bg-slate-50 {{ $s->id === $contextSite->id ? 'bg-purple-50 text-purple-800 font-medium' : 'text-slate-700' }}">
                        <iconify-icon icon="lucide:globe" class="text-base text-slate-400"></iconify-icon>
                        <span class="truncate">{{ $s->name }}</span>
                        @if ($s->id === $contextSite->id)
                            <iconify-icon icon="lucide:check" class="ml-auto text-purple-700"></iconify-icon>
                        @endif
                    </a>
                @endforeach
                <div class="border-t border-slate-100">
                    <a href="{{ route('sites.create') }}" class="flex items-center gap-2 px-3 py-2 text-sm text-purple-700 hover:bg-purple-50 font-medium">
                        <iconify-icon icon="lucide:plus"></iconify-icon> Create site
                    </a>
                </div>
            </div>
        </div>
    @endif
</div>

<nav class="flex-1 px-3 pb-4 space-y-6 overflow-y-auto">
    {{-- Top-level nav --}}
    <div class="space-y-0.5">
        <a href="{{ route('dashboard') }}"
            class="{{ request()->routeIs('dashboard') ? 'bg-purple-600/25 text-white shadow-sm shadow-purple-950/30' : 'text-slate-300 hover:bg-white/10 hover:text-white' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
            <iconify-icon icon="lucide:layout-dashboard" class="text-lg"></iconify-icon> Overview
        </a>
        <a href="{{ route('sites.index') }}"
            class="{{ request()->routeIs('sites.index') || request()->routeIs('sites.create') ? 'bg-purple-600/25 text-white shadow-sm shadow-purple-950/30' : 'text-slate-300 hover:bg-white/10 hover:text-white' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
            <iconify-icon icon="lucide:globe" class="text-lg"></iconify-icon> Sites
        </a>
    </div>

    @if ($contextSite)
        {{-- Site-scoped nav --}}
        <div>
            <p class="px-3 text-[10px] uppercase tracking-wider text-slate-500 font-semibold mb-1.5">{{ $contextSite->slug }}</p>
            <div class="space-y-0.5">
                @foreach ($siteNav as $item)
                    <a href="{{ $item['href'] }}"
                        class="{{ $item['active'] ? 'bg-purple-600/25 text-white shadow-sm shadow-purple-950/30' : 'text-slate-300 hover:bg-white/10 hover:text-white' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
                        <iconify-icon icon="{{ $item['icon'] }}" class="text-lg"></iconify-icon> {{ $item['label'] }}
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Workspace --}}
    <div>
        <p class="px-3 text-[10px] uppercase tracking-wider text-slate-500 font-semibold mb-1.5">Workspace</p>
        <div class="space-y-0.5">
            @if (auth()->user()->isAgency())
                <a href="{{ route('agency.dashboard') }}"
                    class="{{ request()->routeIs('agency.dashboard') ? 'bg-purple-600/25 text-white shadow-sm shadow-purple-950/30' : 'text-slate-300 hover:bg-white/10 hover:text-white' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
                    <iconify-icon icon="lucide:building-2" class="text-lg"></iconify-icon> Clients
                </a>
                <a href="{{ route('agency.dashboard') }}#markup"
                    class="text-slate-300 hover:bg-white/10 hover:text-white flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
                    <iconify-icon icon="lucide:tag" class="text-lg"></iconify-icon> Billing &amp; markup
                </a>
                <a href="{{ route('agency.dashboard') }}#payouts"
                    class="text-slate-300 hover:bg-white/10 hover:text-white flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
                    <iconify-icon icon="lucide:banknote" class="text-lg"></iconify-icon> Payouts
                </a>
            @endif
            <a href="{{ route('support.index') }}"
                class="{{ request()->routeIs('support.*') ? 'bg-purple-600/25 text-white shadow-sm shadow-purple-950/30' : 'text-slate-300 hover:bg-white/10 hover:text-white' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
                <iconify-icon icon="lucide:life-buoy" class="text-lg"></iconify-icon> Support
            </a>
        </div>
    </div>

    @if (auth()->user()->isAdmin())
        <div>
            <p class="px-3 text-[10px] uppercase tracking-wider text-slate-500 font-semibold mb-1.5">Admin</p>
            <a href="{{ route('admin.dashboard') }}"
                class="{{ request()->routeIs('admin.dashboard') ? 'bg-purple-600/25 text-white shadow-sm shadow-purple-950/30' : 'text-slate-300 hover:bg-white/10 hover:text-white' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
                <iconify-icon icon="lucide:shield" class="text-lg"></iconify-icon> Admin Panel
            </a>
            <a href="{{ route('admin.interest') }}"
                class="{{ request()->routeIs('admin.interest') ? 'bg-purple-600/25 text-white shadow-sm shadow-purple-950/30' : 'text-slate-300 hover:bg-white/10 hover:text-white' }} flex items-center gap-3 px-3 py-2 text-sm font-medium rounded-2xl transition-colors">
                <iconify-icon icon="lucide:mail-plus" class="text-lg"></iconify-icon> Interest
            </a>
        </div>
    @endif
</nav>

{{-- User block at bottom --}}
<div class="border-t border-white/10 p-3">
    <a href="{{ route('account.show') }}" class="flex items-center gap-3 px-2 py-2 rounded-2xl hover:bg-white/10">
        <div class="w-8 h-8 bg-purple-500/20 rounded-full flex items-center justify-center flex-shrink-0">
            <span class="text-purple-100 font-semibold text-sm">{{ substr(auth()->user()->name, 0, 1) }}</span>
        </div>
        <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-white truncate">{{ auth()->user()->name }}</p>
            <p class="text-xs text-slate-400 truncate">{{ auth()->user()->email }}</p>
        </div>
        <iconify-icon icon="lucide:settings" class="text-slate-500 flex-shrink-0"></iconify-icon>
    </a>
    <form method="POST" action="{{ route('logout') }}" class="mt-1 px-2">
        @csrf
        <button type="submit" class="w-full text-left text-xs text-slate-500 hover:text-white py-1">Sign out</button>
    </form>
</div>

<script>
    (function() {
        const switcher = document.querySelector('[data-project-switcher]');
        if (!switcher) return;
        const toggle = switcher.querySelector('[data-project-toggle]');
        const menu = switcher.querySelector('[data-project-menu]');
        toggle.addEventListener('click', e => {
            e.stopPropagation();
            menu.classList.toggle('hidden');
        });
        document.addEventListener('click', e => {
            if (!switcher.contains(e.target)) menu.classList.add('hidden');
        });
    })();
</script>
