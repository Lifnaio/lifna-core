{{-- A tool that opens in a popup. The id is the anchor that menus and other pages link to. --}}
<button type="button" id="{{ $id }}" data-tool-popup aria-haspopup="dialog" {{ new \Illuminate\View\ComponentAttributeBag($opens) }}
    class="group flex w-full items-center gap-3 rounded-card border border-line bg-surface p-4 text-left shadow-surface hover:border-line-control hover:bg-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-control bg-terminal text-terminal-fg" aria-hidden="true">
        <iconify-icon icon="{{ $icon }}" class="text-base"></iconify-icon>
    </span>
    <span class="min-w-0 flex-1">
        <span class="block text-sm font-semibold text-fg">{{ $title }}</span>
        <span class="block text-sm text-fg-muted">{{ $summary }}</span>
    </span>
    <iconify-icon icon="lucide:maximize-2" class="shrink-0 text-sm text-fg-subtle group-hover:text-fg" aria-hidden="true"></iconify-icon>
</button>
