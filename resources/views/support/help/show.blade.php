<x-app-layout :title="$article['title']">
    <x-page-header :title="$article['title']" :subtitle="$article['summary']" :breadcrumbs="[
        ['label' => 'Help and support', 'url' => route('support.index')],
        ['label' => $categoryTitle, 'url' => route('support.index') . '#help'],
        ['label' => $article['title']],
    ]" />

    <div class="grid gap-8 lg:grid-cols-[13rem_minmax(0,1fr)]">
        <nav aria-label="Guides" class="text-sm max-lg:hidden">
            @foreach ($categories as $category)
                <h2 @class([
                    'mb-2 text-xs font-medium text-fg-muted',
                    'mt-5' => !$loop->first,
                ])>{{ $category['title'] }}</h2>
                <ul class="space-y-1">
                    @foreach ($category['articles'] as $other => $item)
                        <li>
                            <a href="{{ route('support.help.show', $other) }}" @if ($other === $slug) aria-current="page" @endif
                                @class([
                                    'block rounded-md px-2 py-1.5',
                                    'bg-subtle font-medium text-fg' => $other === $slug,
                                    'text-fg-muted hover:bg-subtle hover:text-fg' => $other !== $slug,
                                ])>{{ $item['title'] }}</a>
                        </li>
                    @endforeach
                </ul>
            @endforeach
        </nav>

        <div class="min-w-0 max-w-prose space-y-6">
            <article data-help-article="{{ $slug }}"
                class="prose prose-sm prose-slate max-w-none dark:prose-invert prose-headings:font-semibold prose-headings:text-fg prose-h2:mt-8 prose-h2:text-base first:prose-h2:mt-0 prose-p:text-fg prose-a:font-medium prose-a:text-accent-fg prose-a:no-underline hover:prose-a:underline prose-strong:text-fg prose-code:rounded prose-code:bg-subtle prose-code:px-1 prose-code:py-0.5 prose-code:font-normal prose-code:text-fg prose-code:before:content-none prose-code:after:content-none prose-pre:bg-slate-950 prose-pre:text-slate-100 [&_pre_code]:bg-transparent [&_pre_code]:p-0 [&_pre_code]:text-slate-100 prose-li:my-0.5 prose-li:text-fg prose-table:text-sm">
                @include('support.help.articles.' . $slug)
            </article>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4 text-sm">
                <span class="text-fg-muted">Did this help? If not, the Lifna team will.</span>
                <x-button size="sm" variant="secondary" icon="lucide:message-square-plus" :href="route('support.create', ['subject' => 'Question about ' . Str::lower($article['title'])])">Ask the Lifna team</x-button>
            </div>

            <nav aria-label="More guides" class="grid gap-3 sm:grid-cols-2">
                @if ($previous)
                    <a href="{{ route('support.help.show', $previous[0]) }}"
                        class="block rounded-card border border-line bg-surface p-4 text-sm hover:border-line-strong">
                        <span class="text-xs text-fg-muted">Previous</span>
                        <span class="mt-1 block font-medium text-fg">{{ $previous[1]['title'] }}</span>
                    </a>
                @else
                    <span class="hidden sm:block"></span>
                @endif
                @if ($next)
                    <a href="{{ route('support.help.show', $next[0]) }}"
                        class="block rounded-card border border-line bg-surface p-4 text-right text-sm hover:border-line-strong">
                        <span class="text-xs text-fg-muted">Next</span>
                        <span class="mt-1 block font-medium text-fg">{{ $next[1]['title'] }}</span>
                    </a>
                @endif
            </nav>

            <div class="lg:hidden">
                @include('support.help._search', ['query' => '', 'placeholder' => 'Search the guides'])
            </div>
        </div>
    </div>
</x-app-layout>
