<x-app-layout title="Create a team">
    <x-page-header title="Create a team" subtitle="Share sites with the people you work with. You'll be the team's owner." icon="lucide:users" />

    <div class="max-w-xl">
        <x-card>
            <form method="POST" action="{{ route('teams.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Team name</label>
                    <input id="name" name="name" type="text" value="{{ old('name') }}" required maxlength="100" autofocus
                        placeholder="Acme web team"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                    @error('name')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex justify-end">
                    <x-button icon="lucide:plus">Create team</x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-app-layout>
