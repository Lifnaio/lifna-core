{{-- The site's plan: the Live trial and how to activate it, or what it is billed as. Lives on the settings page. --}}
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
    $trialProgress = (int) round(min(100, max(0, (($trialDays - $trialDaysLeft) / $trialDays) * 100)));
    $planCardTitle = $isFreeTrial ? 'Live trial' : 'Activate Live';
    $planCardSubtitle = $isFreeTrial
        ? 'Switch to Live when this site is ready for production traffic.'
        : 'Unlock the production features this site needs before launch.';
    $planPriceLabel = $monthlyPriceLabel;
    $planPriceQualifier = $isFreeTrial ? 'after trial' : null;
    $planFeatures = ['Custom domains', 'Free SSL certificates', 'Paid add-ons', 'Production limits'];
@endphp
@if ($site->isFree())
    <section class="overflow-hidden rounded-xl border border-line bg-surface shadow-sm" data-plan-card>
        <div class="p-5">
            <div class="flex items-center justify-between gap-3">
                <h3 class="text-base font-semibold text-fg">{{ $planCardTitle }}</h3>
                @if ($isFreeTrial)
                    <span
                        class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full bg-accent-soft px-2.5 py-0.5 text-xs font-semibold text-accent-fg ring-1 ring-inset ring-accent-line">
                        <iconify-icon icon="lucide:clock" class="text-sm"></iconify-icon>
                        {{ $trialDaysLeft }} {{ \Illuminate\Support\Str::plural('day', $trialDaysLeft) }} left
                    </span>
                @else
                    <span
                        class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full bg-warning-soft px-2.5 py-0.5 text-xs font-semibold text-warning-fg ring-1 ring-inset ring-warning-line">
                        Trial ended
                    </span>
                @endif
            </div>
            <p class="mt-1 text-sm leading-5 text-fg-muted">{{ $planCardSubtitle }}</p>

            @if ($isFreeTrial && $trialEndsAt)
                <div class="mt-4">
                    <div class="h-1.5 overflow-hidden rounded-full bg-subtle" role="progressbar" aria-label="Trial used" aria-valuemin="0" aria-valuemax="100"
                        aria-valuenow="{{ $trialProgress }}">
                        <div class="h-full rounded-full bg-accent-solid" style="width: {{ $trialProgress }}%"></div>
                    </div>
                    <p class="mt-1.5 text-xs text-fg-muted">Trial ends {{ $trialEndsAt->format('j M Y') }}</p>
                </div>
            @endif

            <div class="mt-5 flex items-baseline gap-1.5">
                <span class="text-3xl font-extrabold tracking-tight text-fg">{{ $planPriceLabel }}</span>
                @if ($dealDiscountPence > 0)
                    <span class="text-sm font-medium text-fg-subtle line-through">{{ $standardPriceLabel }}</span>
                @endif
                @if ($planPriceQualifier)
                    <span class="text-sm font-medium text-fg-muted">{{ $planPriceQualifier }}</span>
                @endif
            </div>
            @if ($dealDiscountPence > 0)
                <p class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-accent-fg" data-plan-deal>
                    <iconify-icon icon="lucide:badge-percent" class="text-sm"></iconify-icon>
                    {{ $billingDeal->label() }} · {{ $billingDeal->ends_at ? 'until ' . $billingDeal->ends_at->format('j M Y') : 'no end date' }}
                </p>
            @endif
            <p class="mt-0.5 text-xs text-fg-muted">Per site. Cancel anytime.</p>

            <ul class="mt-4 space-y-2 text-sm text-fg-muted">
                @foreach ($planFeatures as $feature)
                    <li class="flex items-center gap-2">
                        <iconify-icon icon="lucide:check" class="shrink-0 text-base text-success-fg"></iconify-icon>
                        {{ $feature }}
                    </li>
                @endforeach
            </ul>
        </div>
        <div class="border-t border-line bg-subtle/60 px-5 py-4">
            <button type="button" onclick="window.openConfirmModal('plan-modal-{{ $site->slug }}')"
                class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-accent-solid px-4 py-2.5 text-sm font-semibold text-accent-on shadow-sm shadow-purple-900/15 hover:bg-accent-solid-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent">
                <iconify-icon icon="lucide:sparkles" class="text-base"></iconify-icon>
                Activate Live plan
            </button>
        </div>
    </section>
@elseif ($site->isServerBilled())
    <x-card :level="2" title="Plan">
        <div class="flex items-start justify-between gap-3" data-server-plan-card>
            <div>
                <p class="text-sm font-semibold text-fg">Included with your server</p>
                <p class="mt-1 text-sm text-fg-muted">
                    No per-site charge{{ $site->server ? ' on ' . $site->server->name : '' }}. Custom domains and production limits are on.
                </p>
            </div>
            <x-badge tone="success" icon="lucide:server">Server plan</x-badge>
        </div>
    </x-card>
@elseif ($site->isBillingExempt())
    <x-card :level="2" title="Plan" data-plan-free>
        <div class="flex items-start justify-between gap-3">
            <div>
                <p class="text-sm font-semibold text-fg">Free plan</p>
                <p class="mt-1 text-sm text-fg-muted">
                    All Live features, courtesy of Lifna.
                    @if ($billingDeal?->ends_at)
                        Free until {{ $billingDeal->ends_at->format('j M Y') }}, then {{ $standardPriceLabel }}.
                    @endif
                </p>
            </div>
            <x-badge tone="success" icon="lucide:gift">Free</x-badge>
        </div>
    </x-card>
@else
    <x-card :level="2" title="Plan">
        <div class="flex items-start justify-between gap-3">
            <div>
                <p class="text-sm font-semibold text-fg">Live site plan</p>
                <p class="mt-1 text-sm text-fg-muted">
                    {{ $monthlyPriceLabel }}
                    @if ($dealDiscountPence > 0)
                        <span class="text-fg-subtle line-through">{{ $standardPriceLabel }}</span>
                    @endif
                    · billing active
                </p>
                @if ($dealDiscountPence > 0)
                    <p class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-accent-fg" data-plan-deal>
                        <iconify-icon icon="lucide:badge-percent" class="text-sm"></iconify-icon>
                        {{ $billingDeal->label() }} ·
                        {{ $billingDeal->ends_at ? 'until ' . $billingDeal->ends_at->format('j M Y') : 'no end date' }}
                    </p>
                @endif
            </div>
            <x-badge tone="success" icon="lucide:check">Active</x-badge>
        </div>
    </x-card>
@endif
