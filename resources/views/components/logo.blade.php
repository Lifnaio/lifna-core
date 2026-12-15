@props([
    'markClass' => 'w-9 h-9 rounded-lg',
    'textClass' => 'text-xl font-semibold tracking-tight text-slate-900',
    'product' => 'Cloud',
    'productClass' => 'text-purple-700',
    'showText' => true,
    'light' => false,
])

@php
    // APP_NAME may already include the product (e.g. "Lifna Cloud"), which would print it twice.
    $name = config('app.name', 'Lifna');
    if ($product && str_ends_with(strtolower($name), ' ' . strtolower($product))) {
        $name = trim(substr($name, 0, -strlen($product)));
    }
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5']) }}>
    <img data-logo-mark src="{{ asset('images/lifna-icon-512.png') }}" alt="" aria-hidden="true" class="{{ $markClass }} block object-contain">
    @if ($showText)
        <span data-logo-wordmark class="{{ $textClass }}">{{ $name }}@if ($product)
                <span data-logo-product class="{{ $productClass }}">{{ $product }}</span>
            @endif
        </span>
    @endif
</span>
