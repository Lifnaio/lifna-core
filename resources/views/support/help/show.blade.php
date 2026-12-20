<x-app-layout :title="$article['title']">
    <x-page-header :title="$article['title']" :subtitle="$article['summary']" :icon="$article['icon']" :breadcrumbs="[
        ['label' => 'Support', 'url' => route('support.index')],
        ['label' => $categoryTitle, 'url' => route('support.index') . '#help'],
        ['label' => $article['title']],
    ]" />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <div class="min-w-0 space-y-4">
            <x-card padding="p-6 sm:p-8">
                <article data-help-article="{{ $slug }}"
                    class="prose prose-sm prose-slate max-w-none prose-headings:font-semibold prose-headings:text-fg prose-h2:mt-8 prose-h2:text-base first:prose-h2:mt-0 prose-a:font-medium prose-a:text-accent-fg prose-a:no-underline hover:prose-a:underline prose-code:rounded prose-code:bg-subtle prose-code:px-1 prose-code:py-0.5 prose-code:font-normal prose-code:text-fg prose-code:before:content-none prose-code:after:content-none prose-pre:bg-slate-950 prose-pre:text-slate-100 prose-li:my-0.5 prose-table:text-sm">
                    @include('support.help.articles.' . $slug)
                </article>
            </x-card>

            <nav aria-label="More articles" class="grid gap-3 sm:grid-cols-2">
                @if ($previous)
                    <a href="{{ route('support.help.show', $previous[0]) }}"
                        class="group rounded-xl border border-line bg-surface p-4 text-sm shadow-sm hover:border-accent-line">
                        <span class="flex items-center gap-1 text-xs text-fg-muted"><iconify-icon icon="lucide:arrow-left"></iconify-icon> Previous</span>
                        <span class="mt-1 block font-semibold text-fg group-hover:text-accent-fg">{{ $previous[1]['title'] }}</span>
                    </a>
                @else
                    <span class="hidden sm:block"></span>
                @endif
                @if ($next)
                    <a href="{{ route('support.help.show', $next[0]) }}"
                        class="group rounded-xl border border-line bg-surface p-4 text-right text-sm shadow-sm hover:border-accent-line">
                        <span class="flex items-center justify-end gap-1 text-xs text-fg-muted">Next <iconify-icon
                                icon="lucide:arrow-right"></iconify-icon></span>
                        <span class="mt-1 block font-semibold text-fg group-hover:text-accent-fg">{{ $next[1]['title'] }}</span>
                    </a>
                @endif
            </nav>
        </div>

        <aside class="space-y-4">
            @include('support.help._search', ['query' => '', 'placeholder' => 'Search help'])

            <div class="rounded-xl border border-line bg-surface p-4 text-sm shadow-sm">
                <p class="font-medium text-fg">Didn't find your answer?</p>
                <p class="mt-1 text-fg-muted">Open a ticket and the Lifna team will reply here and by email.</p>
                <x-button class="mt-3" size="sm" variant="secondary" icon="lucide:life-buoy" :href="route('support.create', ['subject' => 'Question about ' . Str::lower($article['title'])])">Open a ticket</x-button>
            </div>

            <nav aria-label="Help articles" class="rounded-xl border border-line bg-surface p-2 shadow-sm">
                @foreach ($categories as $category)
                    <p class="px-3 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-fg-subtle first:pt-1">{{ $category['title'] }}</p>
                    @foreach ($category['articles'] as $other => $item)
                        <a href="{{ route('support.help.show', $other) }}" @if ($other === $slug) aria-current="page" @endif
                            @class([
                                'flex items-start gap-2 rounded-lg px-3 py-1.5 text-sm transition-colors',
                                'bg-accent-soft font-medium text-accent-fg' => $other === $slug,
                                'text-fg-muted hover:bg-subtle' => $other !== $slug,
                            ])>
                            <iconify-icon icon="{{ $item['icon'] }}" class="mt-0.5 flex-shrink-0 text-fg-subtle"></iconify-icon>
                            <span class="min-w-0">{{ $item['title'] }}</span>
                        </a>
                    @endforeach
                @endforeach
            </nav>
        </aside>
    </div>
</x-app-layout>
