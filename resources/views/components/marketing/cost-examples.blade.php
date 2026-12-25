{{-- The calculator's own suggestions at today's prices, so the two never disagree. Left out when there are no server prices. --}}
@php
    $catalogue = app(\App\Services\Billing\PlanCatalogue::class);
    $money = fn(int $pence): string => \App\Services\Billing\Money::short($pence);
    $rows = [];
    $guide = app(\App\Services\Infrastructure\ServerSizeGuide::class);
    $steps = app(\App\Services\Infrastructure\PublicServerSizes::class)->steps();
    $terms = \App\Services\Billing\FeeTerms::defaults();
    foreach (
        [[1, 'small', 'small site'], [5, 'small', 'small sites'], [1, 'shop', 'shop'], [20, 'small', 'small sites'], [50, 'small', 'small sites']]
        as [$sites, $kind, $what]
    ) {
        ['servers' => $servers, 'step' => $size] = $guide->suggest($steps, $sites, $kind);
        $plan = $catalogue->recommendedFor($servers);
        if ($plan?->pricePublished && ($size['cost_pence'] ?? null) !== null) {
            $each = config('lifna.plans.management_fee')
                ? app(\App\Services\Infrastructure\ServerCatalogue::class)->customerPrice($size['cost_pence'], $terms)
                : $size['cost_pence'];
            $total = $plan->pricePence + $servers * $each;
            $rows[] = [
                "{$sites} {$what}",
                $servers . ' × ' . $size['cores'] . ' vCPU, ' . $size['memory_gb'] . ' GB',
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
    <p class="mt-2 max-w-2xl text-[15px] leading-relaxed text-fg-muted">What we would suggest for each, at today’s server prices. Yours depend on traffic, size
        and region. Everything is a
        month{{ $catalogue->taxNote() === 'Prices exclude VAT.' ? ', before VAT' : '' }}.
        {{ $catalogue->launchMonths() > 0 ? 'The Lifna plan is shown at its full price, after the launch price ends.' : '' }}
    </p>
    <x-marketing.compare-table :cols="['Websites', 'Managed servers', 'Lifna plan', 'Server cost', 'Total', 'Each website']" :rows="$rows" />
@endif
