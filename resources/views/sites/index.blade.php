<x-app-layout title="Sites">
    <x-page-header title="Sites" subtitle="Drupal sites you manage on Lifna." icon="lucide:globe">
        <x-slot:actions>
            <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($sites->isEmpty())
        <x-card>
            <x-empty-state icon="lucide:globe" title="No sites yet"
                description="Spin up a new Drupal site in about 60 seconds. Start with a fresh Drupal CMS or import an existing GitHub/GitLab repo.">
                <x-slot:action>
                    <x-button :href="route('sites.create')" icon="lucide:plus">Create your first site</x-button>
                </x-slot:action>
            </x-empty-state>
        </x-card>
    @else
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            @foreach ($sites as $site)
                @include('sites._site_card', ['site' => $site])
            @endforeach
        </div>
        <div class="mt-4">{{ $sites->links() }}</div>
    @endif
</x-app-layout>
