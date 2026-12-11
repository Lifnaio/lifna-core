@php
    $iconButton = 'rounded-md px-1.5 py-1 text-slate-500 hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-purple-500/30';
    $textButton = 'rounded-md px-2 py-1 text-xs font-semibold focus:outline-none focus:ring-2';
@endphp
<li class="flex flex-col gap-2 px-5 py-3 sm:flex-row sm:items-center sm:gap-4" data-env-var-row="{{ $row['key'] }}">
    <div class="min-w-0 flex-1">
        <code class="block break-all font-mono text-sm font-medium {{ $row['editable'] ? 'text-slate-900' : 'text-slate-600' }}">{{ $row['key'] }}</code>
        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-500">
            <span data-envvar-value="{{ $row['key'] }}" class="break-all font-mono">{{ $row['masked'] }}</span>
            @if ($row['note'])
                <x-badge class="!px-2 !py-0.5" :tone="$row['editable'] && str_starts_with($row['note'], 'Overrides') ? 'purple' : 'neutral'">{{ $row['note'] }}</x-badge>
            @endif
        </div>
    </div>
    <div class="flex flex-shrink-0 items-center gap-1">
        <button type="button" data-envvar-action="reveal" data-url="{{ $row['reveal_url'] }}" data-key="{{ $row['key'] }}" title="Show / hide value"
            class="{{ $iconButton }}">
            <iconify-icon icon="lucide:eye" class="text-sm"></iconify-icon><span class="sr-only">Reveal {{ $row['key'] }}</span>
        </button>
        <button type="button" data-envvar-action="copy" data-url="{{ $row['reveal_url'] }}" data-key="{{ $row['key'] }}" title="Copy value"
            class="{{ $iconButton }}">
            <iconify-icon icon="lucide:copy" class="text-sm"></iconify-icon><span class="sr-only">Copy {{ $row['key'] }}</span>
        </button>
        @if ($row['editable'])
            <a href="{{ $editUrl($row['key']) }}" data-envvar-action="edit" data-mode="edit" data-key="{{ $row['key'] }}"
                class="{{ $textButton }} text-slate-600 hover:bg-slate-100 hover:text-slate-900 focus:ring-purple-500/30">Edit</a>
            <form method="POST" action="{{ $deleteUrl($row['key']) }}" onsubmit="return confirm(@js($removeConfirm($row['key'])))">
                @csrf @method('DELETE')
                <button type="submit" class="{{ $textButton }} text-red-700 hover:bg-red-50 hover:text-red-900 focus:ring-red-500/30">Remove</button>
            </form>
        @else
            <a href="{{ $editUrl($row['key']) }}" data-envvar-action="edit" data-mode="override" data-key="{{ $row['key'] }}"
                class="{{ $textButton }} text-purple-700 hover:bg-purple-50 hover:text-purple-900 focus:ring-purple-500/30">Override</a>
        @endif
    </div>
</li>
