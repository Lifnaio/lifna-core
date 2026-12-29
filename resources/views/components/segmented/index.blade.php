@props(['label'])
{{-- A few views of the same thing, one of them current. --}}
<nav aria-label="{{ $label }}" data-segmented
    {{ $attributes->merge(['class' => 'inline-flex flex-shrink-0 rounded-control border border-line bg-subtle p-0.5']) }}>
    {{ $slot }}
</nav>
