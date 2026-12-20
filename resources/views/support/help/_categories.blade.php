<div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
    @foreach ($categories as $key => $category)
        <section data-help-category="{{ $key }}" class="rounded-xl border border-line bg-surface p-5 shadow-sm">
            <h3 class="flex items-center gap-2.5 text-sm font-semibold text-fg">
                <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg ring-1 ring-accent-line">
                    <iconify-icon icon="{{ $category['icon'] }}" class="text-base"></iconify-icon>
                </span>
                {{ $category['title'] }}
            </h3>
            <ul class="mt-3 space-y-0.5">
                @foreach ($category['articles'] as $slug => $article)
                    <li>
                        <a href="{{ route('support.help.show', $slug) }}"
                            class="group -mx-2 flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-fg-muted hover:bg-accent-soft hover:text-accent-fg">
                            <iconify-icon icon="lucide:file-text" class="flex-shrink-0 text-fg-subtle group-hover:text-accent-fg"></iconify-icon>
                            <span class="min-w-0">{{ $article['title'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
</div>
