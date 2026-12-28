@props(['items'])
<ul class="mt-8 grid gap-4 md:grid-cols-3">
    @foreach ($items as $tier)
        <li class="flex flex-col rounded-card border border-line bg-surface p-6" data-tier="{{ $tier['key'] }}">
            <h3 class="text-[17px] font-semibold">{{ $tier['name'] }}</h3>
            <p class="mt-1 text-sm md:min-h-10 text-fg-muted">{{ $tier['text'] }}</p>
            <p class="mt-6 flex flex-wrap items-baseline gap-x-2">
                <span @class([
                    'font-mono font-medium tracking-tight',
                    'text-[40px] leading-tight' => $tier['priced'],
                    'text-xl' => !$tier['priced'],
                ])>{{ $tier['price'] }}</span>
                @if ($tier['priced'])
                    <span class="text-sm text-fg-muted">a month</span>
                @endif
            </p>
            @isset($tier['then'])
                <p class="mt-1 text-sm" data-launch-price>{{ $tier['then'] }}</p>
            @endisset
            @isset($tier['yearly'])
                <p class="mt-1 text-sm text-fg-muted" data-yearly-price>{{ $tier['yearly'] }}</p>
            @endisset
            <p class="mt-4 border-t border-line pt-4 text-[15px] font-medium">{{ $tier['servers'] }}</p>
            <ul class="mt-2 flex-1 space-y-1.5 text-sm text-fg-muted">
                @foreach ($tier['list'] as $line)
                    <li>{{ $line }}</li>
                @endforeach
            </ul>
            <x-lifna::button :variant="$tier['featured'] ? 'primary' : 'secondary'" size="lg" :href="$tier['cta'][1]" class="mt-6 w-full">{{ $tier['cta'][0] }}<span class="sr-only">,
                    {{ $tier['name'] }}</span></x-lifna::button>
        </li>
    @endforeach
</ul>
