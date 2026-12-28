<x-app-layout title="Sites">
    @php
        $filtering = $filters['q'] !== '' || $filters['show'] !== 'all';
        $subtitle = ($spaceName ? 'Every site in ' . $spaceName . '.' : 'Every site in your personal space.') . ' Sites that need you are listed first.';
    @endphp
    {{-- A first visit shows the two routes in the page itself, so the header stays bare. --}}
    <x-page-header title="Sites" :subtitle="$hasSites ? $subtitle : null">
        <x-slot:actions>
            @if ($hasSites)
                <x-button variant="secondary" :href="route('sites.migrate')" icon="lucide:arrow-right-left">Migrate a site</x-button>
                <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($hasSites)
        {{-- A short list needs no search; it appears once the cards no longer fit a screen, or while a search is applied. --}}
        @php
            $searchable = $total > 6 || $filtering;
            $countLine =
                $matching . ' ' . str('site')->plural($matching) . ($needYou > 0 ? ' · ' . $needYou . ' ' . ($needYou === 1 ? 'needs' : 'need') . ' you' : '');
        @endphp
        <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            @if ($searchable && ($needYou > 0 || $filters['show'] === 'attention'))
                <nav aria-label="Which sites to show" class="inline-flex self-start rounded-control border border-line bg-subtle p-0.5" data-site-show>
                    @foreach (['all' => ['All sites', $matching], 'attention' => ['Needs you', $needYou]] as $value => [$label, $count])
                        <a href="{{ route('sites.index', array_filter(['q' => $filters['q'], 'show' => $value === 'all' ? null : $value], filled(...))) }}"
                            @if ($filters['show'] === $value) aria-current="true" @endif @class([
                                'rounded-control px-3 py-2 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 sm:py-1',
                                'bg-surface text-fg shadow-surface' => $filters['show'] === $value,
                                'text-fg-muted hover:text-fg' => $filters['show'] !== $value,
                            ])>{{ $label }} <span
                                class="font-normal tabular-nums text-fg-muted">{{ $count }}</span></a>
                    @endforeach
                </nav>
            @else
                <p class="text-sm text-fg-muted" data-site-count>{{ $countLine }}</p>
            @endif
            @if ($searchable)
                <form method="GET" action="{{ route('sites.index') }}" role="search" aria-label="Find a site" class="flex items-center gap-2"
                    data-site-filters>
                    @if ($filters['show'] !== 'all')
                        <input type="hidden" name="show" value="{{ $filters['show'] }}">
                    @endif
                    @if ($filters['q'] !== '')
                        <x-lifna::button variant="ghost" size="sm" :href="route('sites.index', $filters['show'] === 'all' ? [] : ['show' => $filters['show']])">Clear</x-lifna::button>
                    @endif
                    <label for="site-search" class="sr-only">Search sites</label>
                    <x-lifna::input id="site-search" type="search" name="q" :value="$filters['q']" placeholder="Search by name or domain" autocomplete="off"
                        enterkeyhint="search" class="sm:!w-64" />
                </form>
            @endif
        </div>
    @endif

    @if ($sites->isEmpty() && $hasSites)
        <x-card data-site-no-matches>
            <x-empty-state icon="lucide:search-x" title="No sites match" description="Try a different name, or clear the search and filters.">
                <x-slot:action>
                    <x-button variant="secondary" :href="route('sites.index')">Clear filters</x-button>
                </x-slot:action>
            </x-empty-state>
        </x-card>
    @elseif ($sites->isEmpty())
        @php
            $firstName = str(auth()->user()?->name ?? '')
                ->before(' ')
                ->trim()
                ->toString();
            $welcome = ($firstName !== '' ? 'Welcome, ' . $firstName . '. ' : 'Welcome. ') . "Let's get your first site running.";
            $starterNames = collect(\App\Models\Site::starters())->pluck('label')->filter()->values();
            $starterLine =
                ($starterNames->count() > 1 ? $starterNames->slice(0, -1)->implode(', ') . ' or ' . $starterNames->last() : $starterNames->implode('')) .
                ', running in about a minute.';
        @endphp
        <div class="rounded-card border border-line bg-surface p-6 sm:p-10" data-first-visit>
            <div class="mx-auto max-w-xl text-center">
                <h2 class="text-lg font-semibold text-fg">{{ $welcome }}</h2>
                <p class="mt-1 text-sm text-fg-muted">Start fresh from a Drupal starter, or bring a site you already have. You see what it costs before
                    anything is created.</p>
            </div>
            <div class="mx-auto mt-6 grid max-w-2xl gap-3 sm:grid-cols-2">
                <a href="{{ route('sites.create') }}"
                    class="rounded-card border border-line p-4 text-sm transition-colors hover:border-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent">
                    <iconify-icon icon="lucide:sparkles" class="text-lg text-fg" aria-hidden="true"></iconify-icon>
                    <span class="mt-2 block font-medium text-fg">Start a new site</span>
                    <span class="mt-0.5 block text-fg-muted">{{ $starterLine }}</span>
                </a>
                <a href="{{ route('sites.migrate') }}"
                    class="rounded-card border border-line p-4 text-sm transition-colors hover:border-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent">
                    <iconify-icon icon="lucide:arrow-right-left" class="text-lg text-fg" aria-hidden="true"></iconify-icon>
                    <span class="mt-2 block font-medium text-fg">Migrate a site</span>
                    <span class="mt-0.5 block text-fg-muted">From a GitHub repository. Your current site keeps running until you switch.</span>
                </a>
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
            @foreach ($sites as $site)
                @include('sites._site_card', ['site' => $site, 'level' => 2])
            @endforeach
        </div>
        <div class="mt-4">{{ $sites->links() }}</div>
    @endif
</x-app-layout>
