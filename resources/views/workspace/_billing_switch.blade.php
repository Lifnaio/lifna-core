{{-- Monthly or yearly prices for the plans below. Links, so it works without scripts and the choice can be shared. --}}
@if ($soldYearly)
    <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-2">
        <nav aria-label="How often you pay" class="inline-flex rounded-control border border-line bg-subtle p-1" data-billing-switch>
            @foreach (\App\Enums\BillingInterval::cases() as $option)
                <a href="{{ route($route, ['billing' => $option->value]) }}" @if ($option === $billing) aria-current="true" @endif
                    @class([
                        'rounded-control px-4 py-1.5 text-sm font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2',
                        'bg-surface text-fg shadow-surface' => $option === $billing,
                        'text-fg-muted hover:text-fg' => $option !== $billing,
                    ])>{{ ucfirst($option->adverb()) }}</a>
            @endforeach
        </nav>
        @if ($yearlySaving)
            <p class="text-sm text-fg-muted">Pay yearly: {{ $yearlySaving }}</p>
        @endif
    </div>
    @if ($yearlyRefusal && $billing === \App\Enums\BillingInterval::Year)
        <x-lifna::alert tone="info" class="mb-4" data-yearly-refusal>{{ $yearlyRefusal }}</x-lifna::alert>
    @endif
@endif
