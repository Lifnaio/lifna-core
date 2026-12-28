<x-marketing.docs-page :title="$article['title']" :summary="$article['summary']" :headings="$body['headings']" :slug="$slug" :topic="$article['category']" :breadcrumbs="[
    ['label' => 'Docs', 'url' => route('docs.index')],
    ['label' => $categoryTitle, 'url' => route('docs.guides.index') . '#' . $article['category']],
    ['label' => $article['title']],
]">
    {!! $body['html'] !!}
    <x-slot:after>
        <nav aria-label="More guides" class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
            @if ($previous)
                <a href="{{ route('docs.guides.show', $previous[0]) }}" class="block rounded-card border border-line bg-surface p-4 hover:border-line-strong">
                    <span class="flex items-center gap-1 text-xs text-fg-muted"><iconify-icon icon="lucide:arrow-left" aria-hidden="true"></iconify-icon>
                        Previous</span>
                    <span class="mt-1 block font-medium text-fg">{{ $previous[1]['title'] }}</span>
                </a>
            @endif
            @if ($next)
                <a href="{{ route('docs.guides.show', $next[0]) }}"
                    class="block rounded-card border border-line bg-surface p-4 text-right hover:border-line-strong sm:col-start-2">
                    <span class="flex items-center justify-end gap-1 text-xs text-fg-muted">Next <iconify-icon icon="lucide:arrow-right"
                            aria-hidden="true"></iconify-icon></span>
                    <span class="mt-1 block font-medium text-fg">{{ $next[1]['title'] }}</span>
                </a>
            @endif
        </nav>
    </x-slot:after>
</x-marketing.docs-page>
