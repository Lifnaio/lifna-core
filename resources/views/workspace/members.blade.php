<x-app-layout title="Members">
    <x-page-header title="Members" icon="lucide:users" subtitle="Your personal space is just you. Create a team to work on sites with other people." />

    <div class="max-w-3xl space-y-5">
        <x-card>
            <x-empty-state icon="lucide:users" title="Invite people with a team"
                description="Teams share sites. Each member gets a role, from viewer to owner, and you can switch between teams from the top of the sidebar.">
                <x-slot:action>
                    <x-button :href="route('teams.create')" icon="lucide:plus">Create team</x-button>
                </x-slot:action>
            </x-empty-state>
        </x-card>

        @if ($teams->isNotEmpty())
            <x-card title="Your teams" subtitle="Switch to a team to see and manage its members." padding="p-0">
                <ul class="divide-y divide-slate-100">
                    @foreach ($teams as $team)
                        <li class="flex items-center gap-3 px-5 py-3">
                            <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg bg-slate-900 text-xs font-bold text-white">
                                {{ strtoupper(substr($team->name, 0, 1)) }}
                            </span>
                            <span class="min-w-0 flex-1 truncate text-sm font-semibold text-slate-900">{{ $team->name }}</span>
                            <x-badge>{{ $team->membership->role->label() }}</x-badge>
                            <x-button :href="route('teams.show', $team)" variant="secondary" size="sm">Members</x-button>
                        </li>
                    @endforeach
                </ul>
            </x-card>
        @endif
    </div>
</x-app-layout>
