<a href="{{ route('support.help.show', $slug) }}"
    class="group flex gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm transition-colors hover:border-purple-200 hover:bg-purple-50/40">
    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-purple-50 text-purple-700 ring-1 ring-purple-100">
        <iconify-icon icon="{{ $article['icon'] }}" class="text-lg"></iconify-icon>
    </span>
    <span class="min-w-0">
        <span class="block text-sm font-semibold text-slate-900 group-hover:text-purple-800">{{ $article['title'] }}</span>
        <span class="mt-0.5 block text-sm text-slate-600">{{ $article['summary'] }}</span>
    </span>
</a>
