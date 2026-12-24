@props(['brands' => []])
{{-- Puts provider marks before a name. They are decorative, because the name or the text beside it always says which providers. --}}
@php($brands = array_filter($brands, app(\App\Services\MarketingOffer::class)->mayShowLogo(...)))
@if ($brands)
    <span class="flex items-start gap-2">
        <span class="flex h-[1.5em] shrink-0 items-center gap-1.5">
            @foreach ($brands as $brand)
                <x-lifna::brand-logo :brand="$brand" />
            @endforeach
        </span>
        <span>{{ $slot }}</span>
    </span>
@else
    {{ $slot }}
@endif
