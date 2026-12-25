<x-app-layout title="Teams (Admin)">
    <x-page-header title="Accounts" subtitle="Every team, who owns it and any discount it has." />
    @include('admin.partials.tabs', ['group' => 'accounts'])

    <div class="space-y-4">
        <form method="GET" action="{{ route('admin.teams') }}" role="search" class="flex flex-wrap items-center gap-2">
            <div class="min-w-0 basis-full sm:max-w-xs sm:flex-1 sm:basis-auto">
                <x-lifna::search-input id="team-search" name="q" :value="$search" label="Team or member email" />
            </div>
            <label for="team-discounted" class="sr-only">Discount</label>
            <x-lifna::select id="team-discounted" name="discounted" class="!w-auto">
                <option value="">All teams</option>
                <option value="1" @selected($discounted)>Free or discounted</option>
            </x-lifna::select>
            <x-button variant="secondary" type="submit">Filter</x-button>
            <span class="text-xs text-fg-muted sm:ml-auto">{{ number_format($teams->total()) }} {{ Str::plural('team', $teams->total()) }}</span>
        </form>

        <x-lifna::table caption="Teams" data-admin-teams>
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    @foreach (['Team', 'Owner', 'Members', 'Sites', 'Discount', 'Created'] as $heading)
                        <th scope="col" class="px-4 py-2.5 font-medium">{{ $heading }}</th>
                    @endforeach
                    <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($teams as $team)
                    @php($deal = $team->activeBillingDeals->first())
                    <tr class="relative" data-team-row="{{ $team->slug }}">
                        <td data-primary class="px-4 py-3 max-sm:!pr-10">
                            <span class="font-medium text-fg">{{ $team->name }}</span>
                            <span class="mt-0.5 block font-mono text-xs text-fg-muted">{{ $team->slug }}</span>
                        </td>
                        <td data-label="Owner" class="px-4 py-3">{{ $team->members->pluck('email')->join(', ') ?: 'None' }}</td>
                        <td data-label="Members" class="px-4 py-3 font-mono text-xs">{{ $team->members_count }}</td>
                        <td data-label="Sites" class="px-4 py-3 font-mono text-xs">{{ $team->sites_count }}</td>
                        <td data-label="Discount" class="px-4 py-3">@include('admin.billing-deals._account-deal')</td>
                        <td data-label="Created" class="px-4 py-3 text-fg-muted">{{ $team->created_at->format('j M Y') }}</td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            <x-lifna::dropdown :id="'team-menu-' . $team->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $team->name" align="right" size="sm" variant="ghost">
                                @include('admin.billing-deals._account-deal-items', ['type' => 'team', 'target' => $team->slug])
                            </x-lifna::dropdown>
                            @include('admin.billing-deals._end-modal', ['name' => $team->name])
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-fg-muted">No teams match.</td>
                    </tr>
                @endforelse
            </tbody>
        </x-lifna::table>
        <div>{{ $teams->links() }}</div>
    </div>
</x-app-layout>
