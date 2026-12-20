<a href="{{ route('support.help.show', $slug) }}"
    class="group flex gap-3 rounded-xl border border-line bg-surface p-4 shadow-sm transition-colors hover:border-accent-line hover:bg-accent-soft/40">
    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg ring-1 ring-accent-line">
        <iconify-icon icon="{{ $article['icon'] }}" class="text-lg"></iconify-icon>
    </span>
    <span class="min-w-0">
        <span class="block text-sm font-semibold text-fg group-hover:text-accent-fg">{{ $article['title'] }}</span>
        <span class="mt-0.5 block text-sm text-fg-muted">{{ $article['summary'] }}</span>
    </span>
</a>
