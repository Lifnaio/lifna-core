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
                    class="prose prose-sm prose-slate max-w-none prose-headings:font-semibold prose-headings:text-slate-900 prose-h2:mt-8 prose-h2:text-base first:prose-h2:mt-0 prose-a:font-medium prose-a:text-purple-700 prose-a:no-underline hover:prose-a:underline prose-code:rounded prose-code:bg-slate-100 prose-code:px-1 prose-code:py-0.5 prose-code:font-normal prose-code:text-slate-800 prose-code:before:content-none prose-code:after:content-none prose-pre:bg-slate-950 prose-pre:text-slate-100 prose-li:my-0.5 prose-table:text-sm">
                    @include('support.help.articles.' . $slug)
                </article>
            </x-card>

            <nav aria-label="More articles" class="grid gap-3 sm:grid-cols-2">
                @if ($previous)
                    <a href="{{ route('support.help.show', $previous[0]) }}"
                        class="group rounded-xl border border-slate-200 bg-white p-4 text-sm shadow-sm hover:border-purple-200">
                        <span class="flex items-center gap-1 text-xs text-slate-500"><iconify-icon icon="lucide:arrow-left"></iconify-icon> Previous</span>
                        <span class="mt-1 block font-semibold text-slate-900 group-hover:text-purple-800">{{ $previous[1]['title'] }}</span>
                    </a>
                @else
                    <span class="hidden sm:block"></span>
                @endif
                @if ($next)
                    <a href="{{ route('support.help.show', $next[0]) }}"
                        class="group rounded-xl border border-slate-200 bg-white p-4 text-right text-sm shadow-sm hover:border-purple-200">
                        <span class="flex items-center justify-end gap-1 text-xs text-slate-500">Next <iconify-icon
                                icon="lucide:arrow-right"></iconify-icon></span>
                        <span class="mt-1 block font-semibold text-slate-900 group-hover:text-purple-800">{{ $next[1]['title'] }}</span>
                    </a>
                @endif
            </nav>
        </div>

        <aside class="space-y-4">
            @include('support.help._search', ['query' => '', 'placeholder' => 'Search help'])

            <div class="rounded-xl border border-slate-200 bg-white p-4 text-sm shadow-sm">
                <p class="font-medium text-slate-900">Didn't find your answer?</p>
                <p class="mt-1 text-slate-600">Open a ticket and the Lifna team will reply here and by email.</p>
                <x-button class="mt-3" size="sm" variant="secondary" icon="lucide:life-buoy" :href="route('support.create', ['subject' => 'Question about ' . Str::lower($article['title'])])">Open a ticket</x-button>
            </div>

            <nav aria-label="Help articles" class="rounded-xl border border-slate-200 bg-white p-2 shadow-sm">
                @foreach ($categories as $category)
                    <p class="px-3 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-slate-400 first:pt-1">{{ $category['title'] }}</p>
                    @foreach ($category['articles'] as $other => $item)
                        <a href="{{ route('support.help.show', $other) }}" @if ($other === $slug) aria-current="page" @endif
                            @class([
                                'flex items-start gap-2 rounded-lg px-3 py-1.5 text-sm transition-colors',
                                'bg-purple-50 font-medium text-purple-800' => $other === $slug,
                                'text-slate-700 hover:bg-slate-50' => $other !== $slug,
                            ])>
                            <iconify-icon icon="{{ $item['icon'] }}" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                            <span class="min-w-0">{{ $item['title'] }}</span>
                        </a>
                    @endforeach
                @endforeach
            </nav>
        </aside>
    </div>
</x-app-layout>
