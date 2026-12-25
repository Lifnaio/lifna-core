{{-- What Lifna and a server would cost together. Plans come from the catalogue; the server's cost is whatever the visitor
     enters. Lifna creates and bills every server, so the management fee is included where there is one. It runs in the browser, sends nothing anywhere, and works out the first answer here so it reads without JavaScript. --}}
@php
    $catalogue = app(\App\Services\Billing\PlanCatalogue::class);
    $feed = $catalogue->publicFeed();
    $terms = \App\Services\Billing\FeeTerms::defaults();
    $fee = config('lifna.plans.management_fee') ? ['percent' => $terms->managementPercent, 'minimum_pence' => $terms->managementMinimumPence] : null;
    [$sites, $servers, $cost] = [5, 1, 800];
    $plan = $catalogue->recommendedFor($servers);
    $subscription = $plan?->pricePublished ? $plan->pricePence : null;
    $management = $fee === null ? 0 : app(\App\Services\Billing\ServerFeeCalculator::class)->managementFee($cost, $terms)['fee_pence'] * $servers;
    $total = $subscription === null ? null : $subscription + $cost * $servers + $management;
    $short = fn(?int $pence): string => $pence === null ? 'Not known' : \App\Services\Billing\Money::short($pence);
    $launchNote =
        $feed['launch_months'] > 0 && $plan?->launchPence
            ? 'New customers pay ' .
                $short($plan->launchPence) .
                " a month for {$plan->label} for the first {$feed['launch_months']} months. The figures here use the full price."
            : null;
    $trialDays = $feed['trial_days'];
    $largest = $catalogue->largest()?->servers ?? 1;
    $data = ['feed' => $feed, 'fee' => $fee, 'register' => route('register'), 'enquire' => route('interest.create')];
    $label = 'block text-sm font-medium text-fg';
    $range =
        'mt-3 hidden h-6 w-full cursor-pointer accent-fg sm:block focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-accent';
    // A thumb covers a slider's handle, so a phone gets buttons instead.
    $step =
        'flex h-12 w-12 flex-shrink-0 touch-manipulation select-none items-center justify-center rounded-control border border-line-control bg-surface font-mono text-xl text-fg active:bg-subtle aria-disabled:cursor-not-allowed aria-disabled:opacity-40 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent sm:hidden';
@endphp
<div data-pricing-calculator
    {{ $attributes->merge(['class' => 'mt-8 grid overflow-hidden rounded-card border border-line bg-surface lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]']) }}>
    <script type="application/json" data-calculator-data>{!! json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) !!}</script>

    <div class="space-y-8 p-5 sm:p-8">
        @foreach ([['sites', 'Drupal websites', $sites, 50, 'More websites never change the Lifna price.'], ['servers', 'Servers Lifna manages', $servers, $largest + 5, 'Several websites can share one server.']] as [$name, $text, $value, $max, $hint])
            <div>
                <div class="flex items-center justify-between gap-4">
                    <label for="calc-{{ $name }}" class="{{ $label }}">{{ $text }}</label>
                    <div class="flex items-center gap-2">
                        <button type="button" data-step="{{ $name }}" data-by="-1" aria-label="Fewer: {{ $text }}"
                            @if ($value <= 1) aria-disabled="true" @endif class="{{ $step }}"><span aria-hidden="true">−</span></button>
                        <input id="calc-{{ $name }}" data-input="{{ $name }}" type="text" inputmode="numeric" value="{{ $value }}"
                            autocomplete="off" aria-describedby="calc-{{ $name }}-hint calc-{{ $name }}-error"
                            class="h-12 w-16 rounded-control border-line-control bg-surface px-2 text-center font-mono text-base text-fg focus:border-accent focus:ring-2 focus:ring-accent/25 sm:h-11 sm:w-20 sm:px-3 sm:text-right">
                        <button type="button" data-step="{{ $name }}" data-by="1" aria-label="More: {{ $text }}"
                            class="{{ $step }}"><span aria-hidden="true">+</span></button>
                    </div>
                </div>
                <input type="range" data-slider="{{ $name }}" min="1" max="{{ $max }}" value="{{ $value }}"
                    aria-label="{{ $text }}" class="{{ $range }}">
                <p id="calc-{{ $name }}-hint" class="mt-2 text-[13px] text-fg-muted sm:mt-1">{{ $hint }}</p>
                <p id="calc-{{ $name }}-error" data-error="{{ $name }}" hidden class="mt-1 text-[13px] text-danger-fg"></p>
            </div>
        @endforeach

        <div>
            <label for="calc-cost" class="{{ $label }}">Cost of each server, a month</label>
            <div class="relative mt-2 w-40">
                <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center font-mono text-fg-muted" aria-hidden="true">£</span>
                <input id="calc-cost" data-input="cost" type="text" inputmode="decimal" value="{{ $cost / 100 }}" autocomplete="off"
                    aria-describedby="calc-cost-hint calc-cost-error"
                    class="h-11 w-full rounded-control border-line-control bg-surface pl-7 font-mono text-base text-fg focus:border-accent focus:ring-2 focus:ring-accent/25">
            </div>
            <p id="calc-cost-hint" class="mt-2 text-[13px] text-fg-muted">£{{ $cost / 100 }} is only an example. You see the exact
                price of each size before you order, with daily backups and tax included.</p>
            <p id="calc-cost-error" data-error="cost" hidden class="mt-1 text-[13px] text-danger-fg"></p>
        </div>
    </div>

    <div class="border-t border-line bg-canvas p-5 sm:p-8 lg:border-l lg:border-t-0">
        <h3 class="text-[13px] font-medium text-fg-subtle">Estimated total</h3>
        <div data-costs>
            <p class="mt-1 flex flex-wrap items-baseline gap-x-2"><span data-out="monthly"
                    class="font-mono text-[44px] font-medium leading-tight tracking-tight">{{ $short($total) }}</span><span class="text-fg-muted">a
                    month</span></p>
            <p class="mt-1 text-[15px] text-fg-muted"><span data-out="per-site"
                    class="font-mono text-fg">{{ $short($total === null ? null : (int) round($total / $sites)) }}</span>
                for each of <span data-out="sites-count">{{ $sites }} websites</span></p>
            <dl class="mt-6 divide-y divide-line border-y border-line text-sm">
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt><span class="font-medium" data-out="plan">{{ $plan?->label }}</span><span class="block text-[13px] text-fg-muted"
                            data-out="allowance">{{ $plan?->serversLabel() }}</span></dt>
                    <dd class="text-right"><span class="font-mono"
                            data-out="subscription">{{ $subscription === null ? 'To be confirmed' : $short($subscription) }}</span><span
                            class="block text-[13px] text-fg-muted">Paid to Lifna</span></dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt data-out="infrastructure-label">Server, estimated</dt>
                    <dd class="text-right"><span class="font-mono" data-out="infrastructure">{{ $short($cost * $servers) }}</span><span
                            class="block text-[13px] text-fg-muted">Billed by Lifna</span></dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3" data-management @if (!$management) hidden @endif>
                    <dt>Server management fee</dt>
                    <dd class="text-right"><span class="font-mono" data-out="management">{{ $short($management) }}</span><span
                            class="block text-[13px] text-fg-muted">Billed by
                            Lifna</span></dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt>Over a year</dt>
                    <dd class="text-right"><span class="font-mono" data-out="annual">{{ $short($total === null ? null : $total * 12) }}</span><span
                            class="block text-[13px] text-fg-muted"><span
                                data-out="annual-per-site">{{ $short($total === null ? null : (int) round(($total * 12) / $sites)) }}</span> a
                            website</span></dd>
                </div>
            </dl>
        </div>
        <p data-out="launch" class="mt-4 text-sm">{{ $launchNote }}</p>
        <p data-over-limit hidden class="mt-4 text-sm text-fg-muted">Our largest plan covers {{ $largest }} servers. Tell us what you need and we will
            work it out
            with you.</p>
        <x-lifna::button size="lg" class="mt-6 w-full" data-continue
            data-label="{{ $trialDays > 0 ? 'Start a ' . $trialDays . '-day trial' : 'Create an account' }}"
            :href="route('register', ['plan' => $plan?->key, 'servers' => $servers])">{{ $trialDays > 0 ? 'Start a ' . $trialDays . '-day trial' : 'Create an account' }}</x-lifna::button>
        <p class="mt-4 text-[13px] leading-relaxed text-fg-muted">An estimate, not a quote. {{ $feed['tax_note'] }} Whether one server can run your websites
            depends on
            their traffic and size. You can change all of this before you pay.</p>
        <p class="sr-only" role="status" data-out="live"></p>
    </div>
</div>
@pushOnce('marketing-scripts')
    @vite('resources/js/pricing-calculator.js')
@endPushOnce
