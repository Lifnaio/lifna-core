<div class="not-prose relative my-4 overflow-hidden rounded-control border border-terminal-line bg-terminal text-terminal-fg">
    <pre id="{{ $id }}" tabindex="0" aria-label="Command"
        class="overflow-x-auto py-3 pl-4 pr-24 font-mono text-[0.8125rem] leading-6 focus-visible:outline-offset-[-2px]"><code>{!! $code !!}</code></pre>
    <button type="button" data-lifna-copy="{{ $id }}"
        class="absolute right-2 top-2 flex h-8 items-center gap-1.5 rounded-control border border-terminal-line bg-terminal-header px-2 font-sans text-xs text-terminal-fg hover:border-terminal-muted">
        <iconify-icon icon="lucide:copy" aria-hidden="true"></iconify-icon><span data-copy-label>Copy</span><span class="sr-only"> command</span>
    </button>
</div>
