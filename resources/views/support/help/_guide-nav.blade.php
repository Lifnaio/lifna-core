<ul class="space-y-0.5">
    @foreach ($categories as $key => $category)
        <li>
            <details class="group/topic" @if ($article['category'] === $key) open @endif>
                <summary
                    class="flex min-h-9 cursor-pointer list-none items-center gap-2 rounded-control px-2 font-medium text-fg hover:bg-surface [&::-webkit-details-marker]:hidden">
                    <iconify-icon icon="{{ $category['icon'] }}" class="flex-shrink-0 text-base text-fg-muted" aria-hidden="true"></iconify-icon>
                    <span class="min-w-0 flex-1">{{ $category['title'] }}</span>
                    <iconify-icon icon="lucide:chevron-right"
                        class="flex-shrink-0 text-fg-muted transition-transform group-open/topic:rotate-90 motion-reduce:transition-none"
                        aria-hidden="true"></iconify-icon>
                </summary>
                <ul class="mb-3 ml-4 mt-1 border-l border-line">
                    @foreach ($category['articles'] as $other => $item)
                        <li>
                            <a href="{{ route('support.help.show', $other) }}" @if ($other === $slug) aria-current="page" @endif
                                @class([
                                    '-ml-px block border-l-2 py-1.5 pl-4 pr-2 leading-5',
                                    'border-accent font-medium text-accent-fg' => $other === $slug,
                                    'border-transparent text-fg-muted hover:border-line-strong hover:text-fg' =>
                                        $other !== $slug,
                                ])>{{ $item['title'] }}</a>
                        </li>
                    @endforeach
                </ul>
            </details>
        </li>
    @endforeach
</ul>
