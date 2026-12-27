<x-docs-shell :title="$query !== '' ? 'Search the guides' : 'Guides'" description="Step-by-step guides to each part of Lifna, from creating a site to going live.">
    <div class="mx-auto max-w-7xl px-5 py-10 sm:px-6 lg:px-8">
        <x-page-header :title="$query !== '' ? 'Search the guides' : 'Guides'" subtitle="Step-by-step help with each part of Lifna." :breadcrumbs="[['label' => 'Docs', 'url' => route('docs.index')], ['label' => 'Guides']]" />

        <div class="max-w-2xl">
            @include('support.help._search')
        </div>

        @if ($query !== '')
            <section class="mt-6" aria-live="polite">
                <h2 class="text-sm font-semibold text-fg">
                    {{ count($results) === 1 ? '1 guide' : count($results) . ' guides' }} for “{{ $query }}”
                </h2>
                @if ($results === [])
                    <x-card class="mt-3">
                        <x-empty-state icon="lucide:search-x" title="No guides match"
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
            <h2 class="mb-3 text-sm font-semibold text-fg">Browse by topic</h2>
            @include('support.help._categories')
        </section>
    </div>
</x-docs-shell>
