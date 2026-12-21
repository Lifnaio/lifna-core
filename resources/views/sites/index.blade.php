<x-app-layout :title="$isAdmin ? 'All Sites' : 'Sites'">
    @php
        $filtering = $filters['q'] !== '' || $filters['show'] !== 'all' || $filters['sort'] !== 'attention';
        $subtitle = $isAdmin
            ? 'System-wide Drupal sites and account ownership.'
            : ($spaceName ? 'Every site in ' . $spaceName . '.' : 'Every site in your personal space.') .
                ($filters['sort'] === 'attention' ? ' Sites that need you are listed first.' : '');
    @endphp
    {{-- A first visit shows the two routes in the page itself, so the header stays bare. --}}
    <x-page-header :title="$isAdmin ? 'All sites' : 'Sites'" :subtitle="$hasSites || $isAdmin ? $subtitle : null">
        <x-slot:actions>
            @if ($hasSites || $isAdmin)
                <x-button variant="secondary" :href="route('sites.migrate')" icon="lucide:arrow-right-left">Migrate a site</x-button>
                <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($hasSites)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
            @php
                $countLine =
                    $total .
                    ' ' .
                    str('site')->plural($total) .
                    (!$isAdmin && $needYou > 0 ? ' · ' . $needYou . ' ' . ($needYou === 1 ? 'needs' : 'need') . ' you' : '');
            @endphp
            <p class="text-sm text-fg-muted" data-site-count>{{ $countLine }}</p>
            {{-- A short list needs no search; it appears once the cards no longer fit a screen, or while a search is applied. --}}
            @if ($total > 6 || $filtering)
                <form method="GET" action="{{ route('sites.index') }}" role="search" aria-label="Find a site" class="flex flex-wrap items-center gap-2"
                    data-site-filters>
                    <label for="site-search" class="sr-only">Search sites</label>
                    <x-lifna::input id="site-search" type="search" name="q" :value="$filters['q']" placeholder="Search by name or domain" autocomplete="off"
                        class="sm:w-60" />
                    <label for="site-show" class="sr-only">Show</label>
                    <x-lifna::select id="site-show" name="show" class="w-auto">
                        @foreach (['all' => 'All sites', 'attention' => 'Needs you', 'shared' => 'Lifna-managed', 'dedicated' => 'Your servers'] as $value => $label)
                            <option value="{{ $value }}" @selected($filters['show'] === $value)>{{ $label }}</option>
                        @endforeach
                    </x-lifna::select>
                    <label for="site-sort" class="sr-only">Sort by</label>
                    <x-lifna::select id="site-sort" name="sort" class="w-auto">
                        @foreach (['attention' => $isAdmin ? 'Newest first' : 'Needs you first', 'name' => 'By name', 'newest' => 'Newest first'] as $value => $label)
                            @continue($isAdmin && $value === 'newest')
                            <option value="{{ $value }}" @selected($filters['sort'] === $value)>{{ $label }}</option>
                        @endforeach
                    </x-lifna::select>
                    <x-lifna::button variant="secondary" size="sm" type="submit">Apply</x-lifna::button>
                    @if ($filtering)
                        <x-lifna::button variant="ghost" size="sm" :href="route('sites.index')">Clear</x-lifna::button>
                    @endif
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
    @elseif ($sites->isEmpty() && $isAdmin)
        <x-card>
            <x-empty-state icon="lucide:globe" title="No sites on the system yet" description="Customer sites will appear here as they are created." />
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
                <p class="mt-1 text-sm text-fg-muted">Start fresh from a Drupal starter, or bring a site you already have. Both are free until you connect a
                    domain.</p>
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
    @elseif ($isAdmin)
        <x-card padding="p-0">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-line">
                    <thead class="bg-subtle">
                        <tr>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Site</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">User</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Agency</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Status</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Envs</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Usage</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Updated</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-fg-muted">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($sites as $site)
                            @php
                                $statusTone = match ($site->status) {
                                    'active' => 'success',
                                    'provisioning' => 'info',
                                    'failed', 'deleting' => 'danger',
                                    'billing_required' => 'warning',
                                    default => 'neutral',
                                };
                                $billingTone = match ($site->billing_status) {
                                    'active' => 'success',
                                    'exempt' => 'success',
                                    'server' => 'neutral',
                                    'past_due', 'grace_period' => 'warning',
                                    'restricted', 'suspended', 'cancelled' => 'danger',
                                    default => 'neutral',
                                };
                            @endphp
                            <tr class="hover:bg-subtle">
                                <td class="px-5 py-3">
                                    <a href="{{ route('sites.show', $site->slug) }}"
                                        class="text-sm font-semibold text-fg hover:text-accent-fg">{{ $site->name }}</a>
                                    <p class="font-mono text-xs text-fg-muted">{{ $site->custom_domain ?: $site->slug . '.' . config('lifna.domain') }}</p>
                                </td>
                                <td class="px-5 py-3">
                                    <p class="text-sm font-medium text-fg">{{ $site->user->name ?? 'No owner' }}</p>
                                    <p class="text-xs text-fg-muted">{{ $site->user->email ?? '—' }}</p>
                                </td>
                                <td class="px-5 py-3 text-sm text-fg-muted">
                                    {{ $site->agency->name ?? '—' }}
                                </td>
                                <td class="px-5 py-3">
                                    <div class="flex flex-wrap gap-1.5">
                                        <x-badge :tone="$statusTone">{{ str_replace('_', ' ', $site->status) }}</x-badge>
                                        <x-badge
                                            :tone="$billingTone">{{ $site->isServerBilled() ? 'server plan' : str_replace('_', ' ', $site->billing_status) }}</x-badge>
                                    </div>
                                </td>
                                <td class="px-5 py-3 font-mono text-sm text-fg-muted">{{ $site->environments_count }}</td>
                                <td class="px-5 py-3 text-sm text-fg-muted">
                                    @if ($site->currentUsage)
                                        {{ number_format($site->currentUsage->visits) }} visits
                                        @if ($site->currentUsage->over_limit)
                                            <x-badge class="ml-2" tone="danger">Over limit</x-badge>
                                        @elseif ($site->currentUsage->hasAnyWarning())
                                            <x-badge class="ml-2" tone="warning">Warning</x-badge>
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-xs text-fg-muted">{{ $site->updated_at->diffForHumans() }}</td>
                                <td class="px-5 py-3 text-right">
                                    <x-button :href="route('sites.show', $site->slug)" size="sm" variant="secondary" icon="lucide:external-link">Open</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>
        <div class="mt-4">{{ $sites->links() }}</div>
    @else
        <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
            @foreach ($sites as $site)
                @include('sites._site_card', ['site' => $site, 'level' => 2])
            @endforeach
        </div>
        <div class="mt-4">{{ $sites->links() }}</div>
    @endif
</x-app-layout>
