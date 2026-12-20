<x-app-layout title="Create a team">
    <x-page-header title="Create a team" subtitle="Share sites with the people you work with. You'll be the team's owner." icon="lucide:users" />

    <div class="max-w-xl">
        <x-card>
            <form method="POST" action="{{ route('teams.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="name" class="block text-sm font-medium text-fg-muted mb-1">Team name</label>
                    <input id="name" name="name" type="text" value="{{ old('name') }}" required maxlength="100" autofocus
                        placeholder="Acme web team" class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                    @error('name')
                        <p class="mt-1 text-xs text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex justify-end">
                    <x-button icon="lucide:plus">Create team</x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-app-layout>
