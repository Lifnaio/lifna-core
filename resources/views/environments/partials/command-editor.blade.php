@php
    $lines = explode("\n", $value);
@endphp
<div data-command-editor="{{ $name }}" data-default="{{ $default }}"
    class="relative overflow-hidden rounded-card bg-terminal font-mono text-sm leading-6 ring-1 ring-terminal-line focus-within:ring-2 focus-within:ring-accent">
    <div class="pointer-events-none absolute inset-y-0 left-0 w-12 bg-terminal-header" aria-hidden="true"></div>
    <div class="relative min-h-[14rem] py-3">
        <div data-command-rows aria-hidden="true" class="text-terminal-fg">
            @foreach ($lines as $i => $line)
                <div class="flex">
                    <span class="w-12 shrink-0 select-none pr-4 text-right text-terminal-muted">{{ $i + 1 }}</span>
                    <span class="min-w-0 flex-1 whitespace-pre-wrap break-words px-4">{{ $line === '' ? "\u{200B}" : $line }}</span>
                </div>
            @endforeach
        </div>
        <textarea id="{{ $name }}" name="{{ $field ?? $name }}" aria-labelledby="{{ $name }}-label" aria-describedby="{{ $name }}-hint"
            spellcheck="false" autocapitalize="off" autocomplete="off" @readonly($readonly)
            class="absolute inset-y-0 left-12 right-0 block resize-none overflow-hidden whitespace-pre-wrap break-words border-0 bg-transparent px-4 py-3 font-mono text-sm leading-6 text-transparent caret-terminal-fg selection:bg-accent-solid/40 focus:outline-none focus:ring-0">{{ $value }}</textarea>
    </div>
</div>
