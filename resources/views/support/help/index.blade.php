<x-app-layout :title="$query !== '' ? 'Search help' : 'Help articles'">
    <x-page-header :title="$query !== '' ? 'Search help' : 'Help articles'" subtitle="Guides to each part of Lifna." icon="lucide:book-open"
        :breadcrumbs="[['label' => 'Support', 'url' => route('support.index')], ['label' => 'Help articles']]" />

    <div class="max-w-2xl">
        @include('support.help._search')
    </div>

    @if ($query !== '')
        <section class="mt-6" aria-live="polite">
            <h2 class="text-sm font-semibold text-slate-900">
                {{ count($results) === 1 ? '1 article' : count($results).' articles' }} for “{{ $query }}”
            </h2>
            @if ($results === [])
                <x-card class="mt-3">
                    <x-empty-state icon="lucide:search-x" title="No articles match"
                        description="Try another word, browse the topics below, or ask the Lifna team.">
                        <x-slot:action>
                            <x-button :href="route('support.create', ['subject' => $query])" icon="lucide:plus">Open a ticket</x-button>
                        </x-slot:action>
                    </x-empty-state>
                </x-card>
            @else
                <div class="mt-3 grid gap-3 lg:grid-cols-2">
                    @foreach ($results as $slug => $article)
                        @include('support.help._article-link')
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <section class="mt-8">
        <h2 class="mb-3 text-sm font-semibold text-slate-900">Browse by topic</h2>
        @include('support.help._categories')
    </section>
</x-app-layout>
