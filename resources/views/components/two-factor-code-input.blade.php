@props([
    'name' => 'code',
    'length' => 6,
    'autofocus' => false,
    'align' => 'center',
])

@php($invalid = $errors->has($name))

<div data-code-input data-code-length="{{ $length }}">
    {{-- Plain field for browsers without JavaScript; the script swaps in the boxes. --}}
    <input id="{{ $name }}" name="{{ $name }}" type="text" inputmode="numeric" pattern="[0-9 ]*" maxlength="{{ $length + 1 }}"
        autocomplete="one-time-code" required @if ($autofocus) autofocus @endif data-code-value
        class="block h-10 w-full rounded-control border border-line-control bg-surface text-lg font-mono tracking-[0.4em] text-center text-fg shadow-surface focus:border-accent focus:ring-2 focus:ring-accent/25">

    <div data-code-boxes class="hidden gap-2 sm:gap-3 {{ $align === 'start' ? 'justify-start' : 'justify-center' }}" role="group"
        aria-label="{{ $length }}-digit code">
        @for ($i = 0; $i < $length; $i++)
            <input type="text" inputmode="numeric" maxlength="1" aria-label="Digit {{ $i + 1 }}" data-code-box
                @if ($i === 0) autocomplete="one-time-code" @else autocomplete="off" @endif
                class="h-14 w-11 rounded-lg border-2 text-center font-mono text-2xl font-semibold text-fg shadow-sm transition-colors focus:ring-2 focus:ring-accent/20 sm:w-12 {{ $invalid ? 'border-danger bg-danger-soft' : 'border-line-control bg-surface focus:border-accent' }}">
        @endfor
    </div>
</div>

@once
    @vite('resources/js/two-factor-code-input.js')
@endonce
