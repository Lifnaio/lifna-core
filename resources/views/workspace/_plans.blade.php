{{-- The plans on sale. $current is the paid plan's key, or null when there is none to change; $paidEvery is how often it is paid. --}}
@php
    use App\Enums\BillingInterval;
    use App\Services\Billing\Money;
    $billing = $billing ?? BillingInterval::Month;
    $yearly = $billing === BillingInterval::Year;
    $paidEvery = $paidEvery ?? $billing;
    $switches = $billing !== $paidEvery;
    // Someone who has paid for a year adds servers on yearly billing; during a trial nothing is paid yet.
    $yearPaid = $switches && !$yearly && !($trialing ?? false);
    $refused = $yearly && ($yearlyRefusal ?? null) !== null;
    $current = $current ?? null;
    $used = $used ?? 0;
    $suggestedKey = $suggestedKey ?? null;
    $locked = $locked ?? false;
    $deal = $deal ?? null;
    $freeDays = $freeDays ?? 0;
    $currentServers = $currentServers ?? 0;
    $launchMonths = $launchMonths ?? 0;
    $launchEndsAt = $launchEndsAt ?? null;
    $launch = !$yearly && !$deal && ($launchMonths > 0 || $launchEndsAt);
@endphp
<ul class="grid gap-4 md:grid-cols-3">
    @foreach ($plans as $plan)
        @php
            $isCurrent = $plan->key === $current && !$switches;
            $samePlan = $plan->key === $current;
            $price = $yearly ? $plan->yearlyPence ?? 0 : $plan->pricePence;
            $tooSmall = $plan->servers < $used;
            $extra = $used - $plan->servers;
            $moveLabel = $samePlan
                ? 'Switch to ' . $billing->adverb()
                : ($plan->servers > $currentServers
                    ? 'Move up to ' . $plan->label
                    : ($tooSmall
                        ? 'See what to remove'
                        : 'Move down to ' . $plan->label));
        @endphp
        <li @class([
            'flex flex-col rounded-card border bg-surface p-5 shadow-surface',
            'border-fg' => $isCurrent,
            'border-line' => !$isCurrent,
        ]) data-plan="{{ $plan->key }}">
            <div class="flex items-center justify-between gap-2">
                <h3 class="font-semibold text-fg">{{ $plan->label }}</h3>
                @if ($isCurrent)
                    <span class="text-xs font-medium text-fg-muted">Your plan</span>
                @elseif ($plan->key === $suggestedKey)
                    <x-lifna::badge tone="info">Suggested</x-lifna::badge>
                @endif
            </div>
            @if ($yearly && !$plan->soldYearly() && !$isCurrent)
                <p class="mt-3 text-sm text-fg-muted">Monthly only</p>
            @elseif ($plan->price())
                <p class="mt-3"><span
                        class="font-mono text-2xl font-medium text-fg">{{ Money::short($deal ? $price - $deal->discountPence($price, $billing) : ($launch && $plan->launchPence ? $plan->launchPence : $price)) }}</span>
                    <span class="text-sm text-fg-muted">{{ $billing->per() }}</span>
                </p>
                @if ($yearly && !$deal)
                    <p class="mt-1 text-sm text-fg-muted" data-yearly-price>{{ Money::short((int) round($price / 12)) }} a month, paid once a year</p>
                @endif
                @if ($launch && $plan->launchPence)
                    <p class="mt-1 text-sm text-fg" data-launch-price>
                        {{ $launchEndsAt ? 'Until ' . $launchEndsAt->format('j M Y') : 'For your first ' . $launchMonths . ' months' }}, then
                        {{ $plan->price() }} a month</p>
                @endif
                @if ($deal)
                    <p class="mt-1 text-xs font-medium text-success-fg" data-plan-discount>
                        {{ $deal->isFree() ? 'Free' : $deal->label() }}{{ $deal->ends_at ? ' until ' . $deal->ends_at->format('j M Y') : '' }}, usually
                        {{ Money::short($price) }}</p>
                @endif
            @else
                <p class="mt-3 text-sm text-fg-muted">{{ $plan->priceLabel() }}</p>
            @endif
            <p class="mt-3 text-sm font-medium text-fg">{{ $plan->serversLabel() }}</p>
            <p class="mt-1 flex-1 text-sm text-fg-muted">
                {{ $tooSmall && !$isCurrent ? 'You have ' . $used . ' ' . str('server')->plural($used) . '. Remove ' . $extra . ' to use this plan.' : $plan->description }}
            </p>
            @if (!$isCurrent && $canManage && !$locked && app(\App\Services\Billing\PlanCatalogue::class)->canBeBought($plan, $billing) && !$refused)
                @if ($yearPaid && $plan->servers > $currentServers)
                    <p class="mt-4 text-sm text-fg-muted" data-year-paid>You have paid for a year. Move up on yearly billing first, then switch to monthly.</p>
                @elseif ($current)
                    <x-lifna::button variant="secondary" class="mt-4 w-full" :href="route('workspace.subscription.change', ['plan' => $plan->key, 'billing' => $billing->value])">{{ $moveLabel }}</x-lifna::button>
                @elseif (!$tooSmall)
                    <form method="POST" action="{{ route('workspace.subscription.checkout', $plan->key) }}" class="mt-4">
                        <input type="hidden" name="billing" value="{{ $billing->value }}">
                        <x-lifna::button :variant="$plan->key === $suggestedKey ? 'primary' : 'secondary'"
                            class="w-full">{{ $freeDays > 0 ? 'Try ' . $plan->label . ' free' : 'Choose ' . $plan->label }}</x-lifna::button>
                        @csrf
                    </form>
                @endif
            @endif
        </li>
    @endforeach
</ul>
