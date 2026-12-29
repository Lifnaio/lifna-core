{{-- The number of a step, or a tick once Lifna has seen it done. --}}
<span aria-hidden="true" @class([
    'flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border text-xs font-semibold',
    'border-success text-success-fg' => $done ?? false,
    'border-line-strong text-fg' => !($done ?? false),
])>
    @if ($done ?? false)
        <iconify-icon icon="lucide:check"></iconify-icon>
    @else
        {{ $number }}
    @endif
</span>
