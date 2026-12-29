<x-app-layout title="Sites">
    @php
        $filtering = $filters['q'] !== '' || $filters['show'] !== 'all';
        $countLine =
            $matching .
            ' ' .
            str('site')->plural($matching) .
            ($needYou > 0 ? ' · ' . $needYou . ' ' . ($needYou === 1 ? 'needs' : 'need') . ' attention' : '');
    @endphp
    {{-- A first visit shows the two routes in the page itself, so the header stays bare. --}}
    <x-page-header title="Sites" :subtitle="$hasSites ? ($spaceName ? 'Every site in ' . $spaceName . '.' : 'Every site in your personal space.') : null">
        <x-slot:actions>
            @if ($hasSites)
                <x-button variant="secondary" :href="route('sites.migrate')" icon="lucide:arrow-right-left">Migrate a site</x-button>
                <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($hasSites && ($total > 1 || $filtering))
        <x-filter-bar :action="route('sites.index')" label="Find a site" live="#site-results" data-site-filters>
            <x-filter-bar.search name="q" :value="$filters['q']" label="Search by name or domain" />
            <x-filter-bar.select name="show" label="Status" :value="$filters['show']" :options="\App\Services\SiteList::SHOW" />
            <x-filter-bar.select name="sort" label="Sort" :value="$filters['sort']" :options="\App\Services\SiteList::SORT" />
            <x-slot:end>
                <x-segmented label="Layout" data-site-view>
                    @foreach (['list' => ['List', 'lucide:list'], 'grid' => ['Grid', 'lucide:layout-grid']] as $view => [$viewLabel, $viewIcon])
                        <x-segmented.item :href="request()->fullUrlWithQuery(['view' => $view, 'page' => null])" :active="$filters['view'] === $view" :icon="$viewIcon" :label="$viewLabel" />
                    @endforeach
                </x-segmented>
            </x-slot:end>
        </x-filter-bar>
    @endif

    <div id="site-results">
        @if ($hasSites)
            <p class="mb-3 text-xs text-fg-muted" role="status" data-site-count>{{ $countLine }}</p>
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
            @if ($filters['view'] === 'list')
                @include('sites._site_table', ['sites' => $sites, 'cards' => $cards])
            @else
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3">
                    @foreach ($sites as $site)
                        @include('sites._site_card', ['site' => $site, 'card' => $cards[$site->id], 'level' => 2])
                    @endforeach
                </div>
            @endif
            <div class="mt-4">{{ $sites->links() }}</div>
        @endif
    </div>
</x-app-layout>
