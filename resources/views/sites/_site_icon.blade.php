@if ($favicon = $site->favicon?->dataUri())
    {{-- White behind the icon: most are drawn for a light browser tab. --}}
    <span class="flex {{ $size ?? 'h-10 w-10' }} flex-shrink-0 items-center justify-center rounded-control border border-line bg-white" aria-hidden="true"
        data-site-favicon>
        <img src="{{ $favicon }}" alt="" width="28" height="28" class="h-[70%] w-[70%] object-contain">
    </span>
@else
    <span class="flex {{ $size ?? 'h-10 w-10' }} flex-shrink-0 items-center justify-center rounded-control bg-subtle text-xs font-semibold text-fg-muted"
        aria-hidden="true">{{ $initials }}</span>
@endif
