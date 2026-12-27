<x-docs-shell :title="$article['title']" :description="$article['summary']">
    <div
        class="mx-auto max-w-7xl px-5 py-10 sm:px-6 lg:px-8 grid grid-cols-[minmax(0,1fr)] gap-x-10 gap-y-6 lg:grid-cols-[14rem_minmax(0,1fr)] xl:grid-cols-[14rem_minmax(0,1fr)_11rem]">
        <nav aria-label="Guides" class="text-sm max-lg:hidden">
            <div class="space-y-4 lg:sticky lg:top-24 lg:-m-1 lg:max-h-[calc(100dvh-8rem)] lg:overflow-y-auto lg:p-1">
                @include('support.help._search', [
                    'query' => '',
                    'placeholder' => 'Search the guides',
                    'searchId' => 'help-search',
                    'compact' => true,
                ])
                @include('support.help._guide-nav')
            </div>
        </nav>

        <div class="min-w-0 max-w-[42rem]">
            <x-page-header :title="$article['title']" :subtitle="$article['summary']" :breadcrumbs="[
                ['label' => 'Guides', 'url' => route('docs.guides.index')],
                ['label' => $categoryTitle, 'url' => route('docs.guides.index') . '#' . $article['category']],
                ['label' => $article['title']],
            ]" />

            <div class="mb-8 space-y-3">
                <x-lifna::disclosure id="all-guides" title="All guides" :level="2" class="lg:hidden">
                    <nav aria-label="All guides" class="space-y-4 p-4 text-sm">
                        @include('support.help._search', [
                            'query' => '',
                            'placeholder' => 'Search the guides',
                            'searchId' => 'help-search-small',
                            'compact' => true,
                        ])
                        @include('support.help._guide-nav')
                    </nav>
                </x-lifna::disclosure>
                <x-lifna::disclosure id="on-this-page" title="On this page" :level="2" class="xl:hidden">
                    <nav aria-label="Sections">
                        <ul class="px-4 py-2 text-sm sm:px-5">
                            @foreach ($body['headings'] as $id => $heading)
                                <li><a href="#{{ $id }}" class="block py-2 text-fg-muted hover:text-fg">{{ $heading }}</a></li>
                            @endforeach
                        </ul>
                    </nav>
                </x-lifna::disclosure>
            </div>

            {{-- Steps, definitions and commands are styled here, so a guide stays plain HTML. --}}
            <article data-help-article="{{ $slug }}" @class([
                'prose prose-sm prose-slate max-w-none text-[0.9375rem] dark:prose-invert',
                'prose-p:text-fg prose-li:my-2 prose-li:text-fg prose-strong:font-semibold prose-strong:text-fg',
                'prose-headings:font-semibold prose-headings:text-fg prose-h2:mb-3 prose-h2:mt-10 prose-h2:scroll-mt-24 prose-h2:text-lg',
                'prose-a:font-medium prose-a:text-accent-fg prose-a:decoration-accent-fg/40 prose-a:underline-offset-[3px] hover:prose-a:decoration-current',
                'prose-code:rounded prose-code:border prose-code:border-line prose-code:bg-subtle prose-code:px-1 prose-code:py-0.5 prose-code:font-normal prose-code:text-fg prose-code:before:content-none prose-code:after:content-none',
                '[&_ol]:list-none [&_ol]:pl-0 [&_ol>li]:relative [&_ol>li]:my-3 [&_ol>li]:pl-9',
                '[&_ol>li]:before:absolute [&_ol>li]:before:left-0 [&_ol>li]:before:top-0 [&_ol>li]:before:flex [&_ol>li]:before:h-6 [&_ol>li]:before:w-6 [&_ol>li]:before:items-center [&_ol>li]:before:justify-center [&_ol>li]:before:rounded-full [&_ol>li]:before:border [&_ol>li]:before:border-line-strong [&_ol>li]:before:bg-surface [&_ol>li]:before:text-xs [&_ol>li]:before:font-semibold [&_ol>li]:before:text-fg-muted [&_ol>li]:before:content-[counter(list-item)]',
                '[&_dl]:overflow-hidden [&_dl]:rounded-card [&_dl]:border [&_dl]:border-line [&_dl]:bg-surface',
                '[&_dt]:mt-0 [&_dt]:px-4 [&_dt]:pt-3 [&_dt]:text-fg [&_dt:not(:first-child)]:border-t [&_dt:not(:first-child)]:border-line',
                '[&_dd]:mt-0.5 [&_dd]:px-4 [&_dd]:pb-3 [&_dd]:text-fg-muted',
            ])>
                {!! $body['html'] !!}
            </article>

            <div class="mt-12 flex flex-wrap items-center justify-between gap-3 rounded-card border border-line bg-surface p-4 text-sm">
                <span>
                    <span class="block font-medium text-fg">Still stuck?</span>
                    <span
                        class="text-fg-muted">{{ auth()->check() ? 'The Lifna team can help with this.' : 'Sign in and the Lifna team can help with this.' }}</span>
                </span>
                <x-button size="sm" variant="secondary" icon="lucide:message-square-plus" :href="route('support.create', ['subject' => 'Question about ' . Str::lower($article['title'])])">Ask the Lifna team</x-button>
            </div>

            <nav aria-label="More guides" class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                @if ($previous)
                    <a href="{{ route('docs.guides.show', $previous[0]) }}"
                        class="block rounded-card border border-line bg-surface p-4 hover:border-line-strong">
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
        </div>

        <nav aria-labelledby="contents-heading" class="text-sm max-xl:hidden">
            <div class="xl:sticky xl:top-24 xl:max-h-[calc(100dvh-8rem)] xl:overflow-y-auto">
                <h2 id="contents-heading" class="mb-2 text-xs font-medium text-fg-muted">On this page</h2>
                <ul class="border-l border-line" data-contents>
                    @foreach ($body['headings'] as $id => $heading)
                        <li><a href="#{{ $id }}"
                                class="-ml-px block border-l-2 border-transparent py-1.5 pl-3 leading-5 text-fg-muted hover:text-fg aria-[current=location]:border-accent aria-[current=location]:font-medium aria-[current=location]:text-fg">{{ $heading }}</a>
                        </li>
                    @endforeach
                </ul>
            </div>
        </nav>
    </div>

    <script>
        (function() {
            const links = [...document.querySelectorAll('[data-contents] a')];
            const headings = links.map(link => document.getElementById(link.hash.slice(1)));
            let waiting = false;

            const mark = () => {
                waiting = false;
                const root = document.documentElement;
                const atEnd = window.scrollY > 0 && window.scrollY + window.innerHeight >= root.scrollHeight - 2;
                const passed = headings.filter(heading => heading.getBoundingClientRect().top < 120).length;
                // The last sections can be too short to reach the top: there, trust the link that was followed, or count the last one.
                const followed = links.findIndex((link, index) => link.hash === location.hash && headings[index].getBoundingClientRect().top >= 0);
                const current = !atEnd ? passed - 1 : followed >= 0 ? followed : links.length - 1;
                links.forEach((link, index) => index === current ? link.setAttribute('aria-current', 'location') : link.removeAttribute('aria-current'));
            };

            window.addEventListener('scroll', () => {
                if (waiting) return;
                waiting = true;
                requestAnimationFrame(mark);
            }, {
                passive: true
            });
            mark();
        })();
    </script>
</x-docs-shell>
