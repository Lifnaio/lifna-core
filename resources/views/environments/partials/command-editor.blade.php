@php
    $lines = explode("\n", $value);
@endphp
<div data-command-editor="{{ $name }}" data-default="{{ $default }}"
    class="relative overflow-hidden rounded-xl bg-slate-900 font-mono text-sm leading-6 ring-1 ring-slate-800 focus-within:ring-2 focus-within:ring-purple-500">
    <div class="pointer-events-none absolute inset-y-0 left-0 w-12 bg-slate-800/70" aria-hidden="true"></div>
    <div class="relative min-h-[14rem] py-3">
        <div data-command-rows aria-hidden="true" class="text-slate-100">
            @foreach ($lines as $i => $line)
                <div class="flex">
                    <span class="w-12 shrink-0 select-none pr-4 text-right text-slate-500">{{ $i + 1 }}</span>
                    <span class="min-w-0 flex-1 whitespace-pre-wrap break-all px-4">{{ $line === '' ? "\u{200B}" : $line }}</span>
                </div>
            @endforeach
        </div>
        <textarea id="{{ $name }}" name="{{ $field ?? $name }}" aria-labelledby="{{ $name }}-label" aria-describedby="{{ $name }}-hint"
            spellcheck="false" autocapitalize="off" autocomplete="off" @readonly($readonly)
            class="absolute inset-y-0 left-12 right-0 block resize-none overflow-hidden whitespace-pre-wrap break-all border-0 bg-transparent px-4 py-3 font-mono text-sm leading-6 text-transparent caret-white selection:bg-purple-500/40 focus:outline-none focus:ring-0">{{ $value }}</textarea>
    </div>
</div>
