{{-- How this site is paid for: the earlier per-site plan (trial or Live), a free plan, or its owner's server. --}}
@php
    $billingDeal ??= null;
    $basePricePence = config()->integer('lifna.base_price_pence');
    $dealDiscountPence = $billingDeal && !$billingDeal->isFree() ? $billingDeal->discountPence($basePricePence) : 0;
    $poundsLabel = fn(int $pence): string => '£' . ($pence % 100 === 0 ? number_format($pence / 100, 0) : number_format($pence / 100, 2));
    $monthlyPriceLabel = $poundsLabel($basePricePence - $dealDiscountPence) . '/mo';
    $standardPriceLabel = $poundsLabel($basePricePence) . '/mo';
    $isFreeTrial = $site->isFree() && $site->isInTrialPeriod();
    $trialDays = max(1, (int) config('lifna.free_trial_days'));
    $trialEndsAt = $site->trial_ends_at ?? $site->created_at?->copy()->addDays($trialDays);
    $trialDaysLeft = $trialEndsAt ? max(0, (int) ceil(now()->diffInDays($trialEndsAt, false))) : 0;
    $dealLabel = $billingDeal
        ? $billingDeal->label() . ' · ' . ($billingDeal->ends_at ? 'until ' . $billingDeal->ends_at->format('j M Y') : 'no end date')
        : null;
    [$planTitle, $planBadge, $planTone] = match (true) {
        $isFreeTrial => ['Live trial', $trialDaysLeft . ' ' . str('day')->plural($trialDaysLeft) . ' left', 'neutral'],
        $site->isFree() => ['Activate Live', 'Trial ended', 'warning'],
        $site->isServerBilled() => ['Included with your server', 'Server plan', 'neutral'],
        $site->isBillingExempt() => ['No per-site charge', 'Free', 'success'],
        $site->billing_status !== 'active' => ['Live site plan', ucfirst(str_replace('_', ' ', (string) $site->billing_status)), 'warning'],
        default => ['Live site plan', 'Active', 'success'],
    };
    $limits =
        number_format(config()->integer('lifna.usage_limits.visits')) .
        ' visitors a month, ' .
        number_format(config()->integer('lifna.storage.included_mb') / 1024, 0) .
        ' GB of storage included';
@endphp
<x-lifna::card :title="$planTitle" :level="2" :data-plan-card="$site->isFree()" :data-server-plan-card="$site->isServerBilled()" :data-plan-free="$site->isBillingExempt()">
    <x-slot:actions>
        <x-lifna::badge :tone="$planTone">{{ $planBadge }}</x-lifna::badge>
    </x-slot:actions>

    <div class="space-y-4 text-sm text-fg-muted">
        @if ($site->isServerBilled())
            <p>No per-site charge{{ $site->server ? ' on ' . $site->server->name : '' }}, and no visitor or storage allowance: the server's capacity is the
                limit. Custom domains are on.</p>
        @elseif ($site->isBillingExempt())
            <p>All Live features, courtesy of Lifna.
                @if ($billingDeal?->ends_at)
                    Free until {{ $billingDeal->ends_at->format('j M Y') }}, then {{ $standardPriceLabel }}.
                @endif
            </p>
        @else
            <p>
                @if ($site->isFree())
                    This site is on the earlier per-site plan. Switch it to Live when it is ready for production traffic.
                @else
                    This site stays on the earlier per-site plan and is billed as before. Nothing changes unless you choose to move it.
                @endif
            </p>
            @if ($isFreeTrial && $trialEndsAt)
                <x-lifna::progress label="Trial used" :value="max(0, $trialDays - $trialDaysLeft)" :max="$trialDays" :showValue="false" />
                <p class="text-xs">Trial ends {{ $trialEndsAt->format('j M Y') }}</p>
            @endif
            <dl class="divide-y divide-line border-y border-line">
                <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5">
                    <dt class="text-fg">Price</dt>
                    <dd><span class="font-mono font-medium text-fg">{{ $monthlyPriceLabel }}</span>
                        @if ($dealDiscountPence > 0)
                            <span class="line-through">{{ $standardPriceLabel }}</span>
                        @endif
                        {{ $isFreeTrial ? 'after trial, per site' : 'per site' }}
                    </dd>
                </div>
                @if ($dealDiscountPence > 0)
                    <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5" data-plan-deal>
                        <dt class="text-fg">Your deal</dt>
                        <dd>{{ $dealLabel }}</dd>
                    </div>
                @endif
                <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5">
                    <dt class="text-fg">Includes</dt>
                    <dd class="sm:text-right">Custom domains<br>Free SSL certificates<br>Paid add-ons<br>Production limits: {{ $limits }}</dd>
                </div>
            </dl>
        @endif
        @if ($site->isFree())
            <x-lifna::button variant="secondary" onclick="window.openConfirmModal('plan-modal-{{ $site->slug }}')">Activate Live plan</x-lifna::button>
        @endif
    </div>
</x-lifna::card>
