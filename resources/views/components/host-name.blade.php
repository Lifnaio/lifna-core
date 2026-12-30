@props(['host'])
{{-- An address that may wrap, after a dot where it can, so it never ends in the middle of a word. --}}
<span {{ $attributes->merge(['class' => 'min-w-0 [overflow-wrap:anywhere]']) }}>{!! str_replace('.', '.<wbr>', e($host)) !!}</span>
