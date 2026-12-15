@props([
    'markClass' => 'w-9 h-9 rounded-lg',
    'textClass' => 'text-xl font-semibold tracking-tight text-slate-900',
    'product' => 'Cloud',
    'productClass' => 'text-purple-700',
    'showText' => true,
    'light' => false,
])

<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5']) }}>
    <img data-logo-mark src="{{ asset('images/lifna-icon-512.png') }}" alt="" aria-hidden="true" class="{{ $markClass }} block object-contain">
    @if ($showText)
        <span data-logo-wordmark class="{{ $textClass }}">{{ config('app.name', 'Lifna') }}@if ($product)
                <span data-logo-product class="{{ $productClass }}">{{ $product }}</span>
            @endif
        </span>
    @endif
</span>
