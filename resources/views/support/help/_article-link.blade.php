<a href="{{ route('support.help.show', $slug) }}" class="block rounded-card border border-line bg-surface p-4 hover:border-line-strong">
    <span class="flex items-center gap-2 font-medium text-fg">
        <iconify-icon icon="{{ $article['icon'] }}" class="text-fg-muted" aria-hidden="true"></iconify-icon>
        {{ $article['title'] }}
    </span>
    <span class="mt-0.5 block text-sm text-fg-muted">{{ $article['summary'] }}</span>
</a>
