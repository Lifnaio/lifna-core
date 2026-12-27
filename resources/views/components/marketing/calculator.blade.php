{{-- What a realistic setup costs. The visitor says what they run; ServerSizeGuide suggests the servers, at today's prices, and the plan
     follows. It runs in the browser, sends nothing anywhere, and works out the first answer here so it reads without JavaScript. --}}
@php
    use App\Services\Infrastructure\ServerSizeGuide;
    $catalogue = app(\App\Services\Billing\PlanCatalogue::class);
    $guide = app(ServerSizeGuide::class);
    $steps = app(\App\Services\Infrastructure\PublicServerSizes::class)->steps();
    $feed = $catalogue->publicFeed();
    $terms = \App\Services\Billing\FeeTerms::defaults();
    $fee = config('lifna.plans.management_fee') ? ['percent' => $terms->managementPercent, 'minimum_pence' => $terms->managementMinimumPence] : null;
    $sites = 5;
    ['servers' => $servers, 'step' => $size] = $guide->suggest($steps, $sites, $guide->need(ServerSizeGuide::DEFAULT));
    $cost = $size['cost_pence'] ?? null;
    $plan = $catalogue->recommendedFor($servers);
    $subscription = $plan?->pricePublished ? $plan->pricePence : null;
    $management =
        $fee === null || $cost === null ? 0 : app(\App\Services\Billing\ServerFeeCalculator::class)->managementFee($cost, $terms)['fee_pence'] * $servers;
    $total = $subscription === null || $cost === null ? null : $subscription + $cost * $servers + $management;
    $short = fn(?int $pence): string => $pence === null ? 'To be confirmed' : \App\Services\Billing\Money::short($pence);
    $launchNote =
        $feed['launch_months'] > 0 && $plan?->launchPence
            ? 'New customers pay ' .
                $short($plan->launchPence) .
                " a month for {$plan->label} for the first {$feed['launch_months']} months. The figures here use the full price."
            : null;
    $trialDays = $feed['trial_days'];
    $largest = $catalogue->largest()?->servers ?? 1;
    $data = [
        'feed' => $feed,
        'fee' => $fee,
        'guide' => $guide->forBrowser($steps),
        'register' => route('register'),
        'enquire' => route('interest.create'),
    ];
    $traffic = ($sites * ServerSizeGuide::VISITS[0] * ServerSizeGuide::VISIT_MB) / 1000;
    // On sale once the plans feed carries a yearly price.
    $sellsYearly = array_filter(array_column($feed['plans'], 'yearly_price_pence')) !== [];
    $select =
        'mt-2 h-12 w-full rounded-control border-line-control bg-surface text-base text-fg focus:border-accent focus:ring-2 focus:ring-accent/25 sm:h-11 sm:text-sm';
    $label = 'block text-sm font-medium text-fg';
    $range =
        'mt-3 hidden h-6 w-full cursor-pointer accent-fg sm:block focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-accent';
    // A thumb covers a slider's handle, so a phone gets buttons instead.
    $step =
        'flex h-12 w-12 flex-shrink-0 touch-manipulation select-none items-center justify-center rounded-control border border-line-control bg-surface font-mono text-xl text-fg active:bg-subtle aria-disabled:cursor-not-allowed aria-disabled:opacity-40 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent sm:hidden';
    $numbers = [
        'sites' => ['Drupal websites', $sites, 50],
        'servers' => ['Servers', $servers, $largest + 5],
    ];
@endphp
<div data-pricing-calculator
    {{ $attributes->merge(['class' => 'mt-8 grid grid-cols-1 overflow-hidden rounded-card border border-line bg-surface lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]']) }}>
    <script type="application/json" data-calculator-data>{!! json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) !!}</script>

    <div class="space-y-8 p-4 sm:p-8">
        @foreach ($numbers as $name => [$text, $value, $max])
            <div>
                <div class="flex items-center justify-between gap-3">
                    <label for="calc-{{ $name }}" class="{{ $label }}" data-out="{{ $name }}-label">{{ $text }}</label>
                    <div class="flex items-center gap-1.5">
                        <button type="button" data-step="{{ $name }}" data-by="-1" aria-label="Fewer: {{ $text }}"
                            @if ($value <= 1) aria-disabled="true" @endif class="{{ $step }}"><span aria-hidden="true">−</span></button>
                        <input id="calc-{{ $name }}" data-input="{{ $name }}" type="text" inputmode="numeric" value="{{ $value }}"
                            autocomplete="off" aria-describedby="calc-{{ $name }}-hint calc-{{ $name }}-error"
                            class="h-12 w-14 rounded-control border-line-control bg-surface px-2 text-center font-mono text-base text-fg focus:border-accent focus:ring-2 focus:ring-accent/25 sm:h-11 sm:w-20 sm:px-3 sm:text-right">
                        <button type="button" data-step="{{ $name }}" data-by="1" aria-label="More: {{ $text }}"
                            class="{{ $step }}"><span aria-hidden="true">+</span></button>
                    </div>
                </div>
                <input type="range" data-slider="{{ $name }}" min="1" max="{{ $max }}" value="{{ $value }}"
                    aria-label="{{ $text }}" class="{{ $range }}">
                @if ($name === 'sites')
                    <p id="calc-sites-hint" class="mt-2 text-[13px] text-fg-muted sm:mt-1">More websites never change the Lifna price.</p>
                @else
                    <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-fg-muted sm:mt-1">
                        <p id="calc-servers-hint" data-out="suggested" tabindex="-1" class="focus:outline-none">We suggest {{ $servers }} for
                            {{ $sites }} websites like these.</p>
                        <button type="button" data-use-suggested hidden class="min-h-8 font-medium text-accent-fg underline underline-offset-4">Use
                            {{ $servers }}</button>
                    </div>
                    <p data-too-few data-out="too-few" hidden class="mt-3 rounded-control border border-line bg-warning-soft px-3 py-2 text-sm text-warning-fg">
                    </p>
                    <p data-too-many hidden class="mt-1 text-[13px] text-fg-muted">That is more servers than websites. One for each is the most you would need.
                    </p>
                @endif
                <p id="calc-{{ $name }}-error" data-error="{{ $name }}" hidden class="mt-1 text-[13px] text-danger-fg"></p>
            </div>
            @if ($name === 'sites')
                <fieldset>
                    <legend class="{{ $label }} mb-3">What are most of them like?</legend>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (ServerSizeGuide::KINDS as $key => $kind)
                            <label
                                class="flex h-12 cursor-pointer items-center justify-center rounded-control border border-line-control bg-surface text-sm text-fg has-[:checked]:border-fg has-[:checked]:bg-fg has-[:checked]:font-medium has-[:checked]:text-canvas has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-accent sm:h-11">
                                <input type="radio" name="calc-kind" value="{{ $key }}" data-kind class="sr-only" aria-describedby="calc-kind-hint"
                                    @checked($key === 'small')>{{ $kind['label'] }}
                            </label>
                        @endforeach
                    </div>
                    <p id="calc-kind-hint" data-out="kind" class="mt-2 text-[13px] text-fg-muted">{{ ServerSizeGuide::KINDS['small']['description'] }}</p>
                </fieldset>
                <div class="grid gap-x-4 gap-y-8 sm:grid-cols-2">
                    <div>
                        <label for="calc-visits" class="{{ $label }}">Visits to each, a month</label>
                        <select id="calc-visits" data-visits class="{{ $select }}">
                            @foreach (ServerSizeGuide::VISITS as $visits)
                                <option value="{{ $visits }}">Up to {{ number_format($visits) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="calc-files" class="{{ $label }}">Files on each</label>
                        <select id="calc-files" data-files class="{{ $select }}">
                            @foreach (ServerSizeGuide::FILES_GB as $files)
                                <option value="{{ $files }}">Up to {{ $files }} GB</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <fieldset aria-describedby="calc-services-hint">
                    <legend class="{{ $label }} mb-3">Services each one uses</legend>
                    <div class="grid grid-cols-[repeat(auto-fit,minmax(8.5rem,1fr))] gap-2 sm:grid-cols-2">
                        @foreach (ServerSizeGuide::SERVICES as $key => $service)
                            <label
                                class="flex cursor-pointer items-start gap-2.5 rounded-control border border-line-control bg-surface p-3 has-[:checked]:border-fg has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-accent">
                                <input type="checkbox" value="{{ $key }}" data-service
                                    class="mt-0.5 h-5 w-5 flex-shrink-0 rounded border-line-control text-fg focus:ring-0 focus:ring-offset-0">
                                <span class="min-w-0"><span class="block text-sm font-medium text-fg">{{ $service['label'] }}</span><span
                                        class="block text-[13px] text-fg-muted">{{ $service['description'] }}</span></span>
                            </label>
                        @endforeach
                    </div>
                    <p id="calc-services-hint" class="mt-2 text-[13px] text-fg-muted">Lifna doesn’t charge for these. They use the server’s memory, so they can
                        change its size.</p>
                </fieldset>
                <div class="flex items-start gap-3">
                    <input type="checkbox" id="calc-staging" data-staging aria-describedby="calc-staging-hint"
                        class="mt-0.5 h-5 w-5 rounded border-line-control text-fg focus:ring-2 focus:ring-accent/25">
                    <div>
                        <label for="calc-staging" class="{{ $label }}">Keep a staging copy of each</label>
                        <p id="calc-staging-hint" data-out="staging-hint" class="mt-1 text-[13px] text-fg-muted">For trying changes before they go live.</p>
                        <div class="mt-3 flex items-start gap-3" data-apart-row hidden>
                            <input type="checkbox" id="calc-apart" data-apart checked aria-describedby="calc-apart-hint"
                                class="mt-0.5 h-5 w-5 rounded border-line-control text-fg focus:ring-2 focus:ring-accent/25">
                            <div>
                                <label for="calc-apart" class="{{ $label }}">On a separate server</label>
                                <p id="calc-apart-hint" class="mt-1 text-[13px] text-fg-muted">Untick to share the live site’s server, and compare the total.
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        @endforeach
        <p class="border-t border-line pt-5 text-[13px] leading-relaxed text-fg-muted">Lifna creates each server and sets it up for Drupal, then deploys and
            backs up the sites on it.</p>
    </div>

    <div class="border-t border-line bg-canvas p-4 sm:p-8 lg:border-l lg:border-t-0">
        <section aria-labelledby="calc-size-h" class="rounded-control border border-line bg-surface p-4" data-size>
            <h3 id="calc-size-h" class="text-[15px] font-medium" data-out="server-count">
                {{ $servers === 1 ? 'One server' : $servers . ' servers' }}</h3>
            {{-- The script copies the first row for each kind of server. --}}
            <ul class="mt-3 divide-y divide-line border-t border-line" data-servers>
                <li class="py-3 last:pb-0">
                    <div class="flex items-baseline justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <span class="text-sm font-medium" data-server="name">Server 1</span>
                            <x-lifna::badge tone="success" data-server="production">Production</x-lifna::badge>
                            <x-lifna::badge tone="info" data-server="staging" hidden>Staging</x-lifna::badge>
                            <x-lifna::badge tone="neutral" data-server="spare" hidden>Spare</x-lifna::badge>
                        </div>
                        <span class="flex-shrink-0 font-mono text-sm" data-server="cost">{{ $cost === null ? '' : $short($cost) }}</span>
                    </div>
                    <p class="mt-1.5 font-mono text-[13px]" data-server="size">
                        {{ $size['cores'] . ' vCPU · ' . $size['memory_gb'] . ' GB memory' . ($size['disk_gb'] === null ? '' : ' · ' . $size['disk_gb'] . ' GB disk') }}
                    </p>
                    <p class="mt-1 text-[13px] text-fg-muted" data-server="runs">{{ $sites }} websites.</p>
                </li>
            </ul>
        </section>

        @if ($sellsYearly)
            <fieldset class="mt-6">
                <legend class="sr-only">How to pay for the Lifna plan</legend>
                <div class="grid grid-cols-2 gap-2">
                    @foreach (['month' => 'Pay monthly', 'year' => 'Pay yearly'] as $value => $text)
                        <label
                            class="flex h-11 cursor-pointer items-center justify-center rounded-control border border-line-control bg-surface text-sm text-fg has-[:checked]:border-fg has-[:checked]:bg-fg has-[:checked]:font-medium has-[:checked]:text-canvas has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-accent">
                            <input type="radio" name="calc-billing" value="{{ $value }}" data-billing class="sr-only"
                                @checked($value === 'month')>{{ $text }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif
        <h3 class="mt-6 text-[13px] font-medium text-fg-subtle">Estimated total</h3>
        <div data-costs>
            <p class="mt-1 flex flex-wrap items-baseline gap-x-2"><span data-out="monthly"
                    class="font-mono text-[44px] font-medium leading-tight tracking-tight">{{ $short($total ?? $subscription) }}</span><span
                    class="text-fg-muted" data-out="unit">{{ $total === null ? 'a month, plus servers' : 'a month' }}</span></p>
            <p class="mt-1 text-[15px] text-fg-muted" data-known @if ($total === null) hidden @endif><span data-out="per-site"
                    class="font-mono text-fg">{{ $short($total === null ? null : (int) round($total / $sites)) }}</span>
                for each of <span data-out="sites-count">{{ $sites }} websites</span></p>
            <p class="mt-3 text-sm" data-rhythm data-out="rhythm" hidden></p>
            <dl class="mt-6 divide-y divide-line border-y border-line text-sm">
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt><span class="font-medium" data-out="plan">{{ $plan?->label }} plan</span><span class="block text-[13px] text-fg-muted"
                            data-out="allowance">{{ $plan ? 'For ' . lcfirst($plan->serversLabel()) : '' }}</span></dt>
                    <dd class="font-mono" data-out="subscription">{{ $short($subscription) }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt><span class="font-medium" data-out="infrastructure-label">{{ $servers . ' ' . str('server')->plural($servers) }}</span><span
                            class="block text-[13px] text-fg-muted">At Hetzner, with daily backups and tax</span></dt>
                    <dd class="flex-shrink-0 whitespace-nowrap text-right font-mono" data-out="infrastructure">
                        {{ $cost === null ? 'Shown when you order' : $short($cost * $servers) }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3" data-management @if (!$management) hidden @endif>
                    <dt>Lifna fee for servers</dt>
                    <dd class="font-mono" data-out="management">{{ $short($management) }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt><span class="font-medium">Traffic</span><span class="block text-[13px] text-fg-muted" data-out="traffic-note">Included. Hetzner
                            allows
                            {{ (ServerSizeGuide::INCLUDED_TRAFFIC_GB / 1000) * $servers }} TB a month.</span></dt>
                    <dd class="flex-shrink-0 text-right font-mono" data-out="traffic">About {{ $traffic }} GB</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3" data-annual @if ($total === null) hidden @endif>
                    <dt>Over a year</dt>
                    <dd class="font-mono" data-out="annual">{{ $short($total === null ? null : $total * 12) }}</dd>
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
        <p class="mt-4 text-[13px] leading-relaxed text-fg-muted">A guide, not a quote or a limit. {{ $feed['tax_note'] }} Memory comes from tests on
            Drupal 11. Shops, extra modules and busy times are estimates. Server prices follow Hetzner’s and the euro. Lifna shows how full each server is, and
            you can move up a size later.</p>
        <p class="sr-only" role="status" data-out="live"></p>
    </div>
</div>
@pushOnce('marketing-scripts')
    @vite('resources/js/pricing-calculator.js')
@endPushOnce
