{{-- Made-up server costs with the real plan prices, so a price change never leaves an example behind. --}}
@php
    $catalogue = app(\App\Services\Billing\PlanCatalogue::class);
    $money = fn(int $pence): string => \App\Services\Billing\Money::short($pence);
    $rows = [];
    foreach ([[1, 1, 500], [5, 1, 1000], [15, 3, 1000], [50, 10, 600]] as [$sites, $servers, $each]) {
        $plan = $catalogue->recommendedFor($servers);
        if ($plan?->pricePublished) {
            $total = $plan->pricePence + $servers * $each;
            $rows[] = [
                (string) $sites,
                (string) $servers,
                $plan->label . ', ' . $money($plan->pricePence),
                $money($servers * $each),
                $money($total),
                $money((int) round($total / $sites)),
            ];
        }
    }
@endphp
@if ($rows)
    <h3 class="mt-12 text-lg font-semibold">Examples</h3>
    <p class="mt-2 max-w-2xl text-[15px] leading-relaxed text-fg-muted">The server costs here are made up to show the sums. Yours depend on the provider, region,
        size, traffic,
        storage and backups, and on how much your sites need. Everything is a month{{ $catalogue->taxNote() === 'Prices exclude VAT.' ? ', before VAT' : '' }}.
        {{ $catalogue->launchMonths() > 0 ? 'The Lifna plan is shown at its full price, after the launch price ends.' : '' }}
    </p>
    <x-marketing.compare-table :cols="['Websites', 'Servers', 'Lifna plan', 'Example server cost', 'Total', 'Each website']" :rows="$rows" />
@endif
