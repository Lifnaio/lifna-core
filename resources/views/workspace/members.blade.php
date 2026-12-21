<x-app-layout title="Members">
    <x-lifna::page-header title="Members" subtitle="Your personal space is just you. Create a team to work on sites with other people.">
        <x-slot:actions>
            <x-lifna::button :href="route('teams.create')" icon="lucide:plus">Create team</x-lifna::button>
        </x-slot:actions>
    </x-lifna::page-header>

    <div class="space-y-6">
        <div class="rounded-card border border-line bg-surface shadow-surface">
            <x-lifna::empty-state icon="lucide:users" title="Invite people with a team"
                description="Teams share sites. Each member gets a role, from viewer to owner, and you can switch between teams from the header." />
        </div>

        @if ($teams->isNotEmpty())
            <section aria-labelledby="teams-h">
                <h2 id="teams-h" class="mb-3 text-sm font-semibold text-fg">Your teams</h2>
                <x-lifna::table caption="Your teams">
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Team</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Your role</th>
                            <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($teams as $team)
                            <tr>
                                <td data-primary class="px-4 py-3 font-medium text-fg">{{ $team->name }}</td>
                                <td data-label="Your role" class="px-4 py-3">{{ $team->membership->role->label() }}</td>
                                <td data-label="Members" class="px-4 py-3 sm:text-right">
                                    <x-lifna::link :href="route('teams.show', $team)">Members<span class="sr-only"> of {{ $team->name }}</span></x-lifna::link>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            </section>
        @endif
    </div>
</x-app-layout>
