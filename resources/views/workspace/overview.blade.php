@php
    use App\Enums\BillingInterval;
    use App\Enums\WorkspaceBillingState as State;
    use App\Services\Billing\Money;
    $active = $subscription !== null && $subscription->isPaid() && !$subscription->hasEnded();
    $daysLeft = $subscription?->trial_ends_at ? max(0, (int) ceil(now()->diffInDays($subscription->trial_ends_at))) : 0;
    [$tone, $label] = match ($state) {
        State::Trial => $active
            ? [
                'info',
                $workspace->plan_starts_at?->isFuture()
                    ? 'Starts ' . $subscription->trial_ends_at->format('j M')
                    : 'Trial, ' . $daysLeft . ' ' . str('day')->plural($daysLeft) . ' left',
            ]
            : ['info', 'Trial, ' . $daysLeft . ' ' . str('day')->plural($daysLeft) . ' left'],
        State::Grace => ['warning', $subscription?->past_due_since ? 'Payment due' : 'Ended'],
        State::Paused => ['danger', 'Paused'],
        State::NoPlan => ['neutral', 'No plan'],
        default => $subscription?->cancels_at ? ['neutral', 'Ending'] : ['success', 'Active'],
    };
    $renews = $subscription?->current_period_ends_at?->format('j M Y');
    $paying = $active
        ? Money::short(
            max(
                0,
                $subscription->price_pence -
                    ($deal?->discountPence($subscription->price_pence, $subscription->billing_interval) ?? 0) -
                    ($launchEndsAt ? $plan?->launchOffPence() ?? 0 : 0),
            ),
        )
        : '';
    $then =
        $launchEndsAt && $plan?->launchPence
            ? ' That is the launch price. It is ' . Money::short($subscription->price_pence) . ' a month from ' . $launchEndsAt->format('j M Y') . '.'
            : '';
    $planLine = match (true) {
        $state === State::NoPlan => 'Choose a plan, or start a trial, to add servers.',
        $state === State::Trial && $active => $paying .
            ' ' .
            $subscription->billing_interval->per() .
            ' from ' .
            $subscription->trial_ends_at->format('j M Y') .
            '.' .
            $then .
            ' The plan costs nothing before the trial ends. Servers are charged from the day they are created.',
        $state === State::Trial => 'Your trial ends on ' . $subscription->trial_ends_at->format('j M Y') . '. Nothing is charged unless you choose a plan.',
        $active => $paying .
            ' ' .
            $subscription->billing_interval->per() .
            '.' .
            $then .
            ($renews && !$subscription->cancels_at ? ' Renews on ' . $renews . '.' : ''),
        default => 'Ended on ' . ($subscription?->endedOn()?->format('j M Y') ?? 'an earlier date') . '.',
    };
    $peopleCount = $workspace->team ? $workspace->team->members()->count() : 1;
    $lifnaRows = [];
    $payYearly = $listPence > 0 && $interval === BillingInterval::Year;
    if ($listPence > 0) {
        $lifnaRows[] = [
            'Lifna subscription',
            ($nextPlan ?? $plan)?->label . ', ' . $interval->adverb(),
            Money::full($listPence),
            $interval === BillingInterval::Year ? 'a year' : null,
        ];
        if ($deal) {
            $lifnaRows[] = [
                'Your discount',
                $deal->label() . ($deal->ends_at ? ', until ' . $deal->ends_at->format('j M Y') : ''),
                Money::full($subscriptionPence - $listPence),
                null,
            ];
        }
    }
    if ($launchOffPence > 0) {
        $lifnaRows[] = ['Launch price', 'Until ' . $launchEndsAt->format('j M Y'), Money::full(-$launchOffPence), null];
    }
    if ($lifnaServers > 0) {
        $lifnaRows[] = [
            'Servers billed through Lifna',
            $lifnaServers . ' ' . str('server')->plural($lifnaServers) . ', invoiced on the 1st',
            Money::full($lifnaServersPence),
            null,
        ];
    }
    $uninvoiced = count(array_filter($servers, fn($row) => $row['through_lifna'] && !$row['invoiced']));
    if ($uninvoiced > 0) {
        $lifnaRows[] = ['Servers not invoiced', $uninvoiced . ' ' . str('server')->plural($uninvoiced) . ' with no price recorded', 'Nothing', null];
    }
    $own = array_values(array_filter($servers, fn($row) => !$row['through_lifna']));
    $ownRows = array_map(
        fn($row) => [
            $row['server']->name,
            'Your own server',
            $row['server']->own_cost_pence === null ? 'Not known' : Money::full($row['server']->own_cost_pence),
            $row['server']->own_cost_pence === null ? null : 'Entered by you',
        ],
        $own,
    );
@endphp
<x-app-layout title="Usage and billing">
    @include('workspace._plan_tabs', ['current' => 'overview', 'workspaceName' => $workspace->name()])
    <div class="mt-6 space-y-6">
        @if ($justPaid && !$active)
            <x-lifna::alert tone="info" title="We are waiting for Stripe to confirm your payment">This usually takes a few seconds.
                <x-lifna::link :href="route('workspace.overview', ['started' => 1])">Check again</x-lifna::link></x-lifna::alert>
        @endif
        @include('workspace._notice')
        <section aria-labelledby="plan-h" class="rounded-card border border-line bg-surface shadow-surface" data-plan-summary>
            <div class="flex flex-wrap items-start justify-between gap-4 p-4 sm:p-5">
                <div>
                    <h2 id="plan-h" class="flex flex-wrap items-center gap-2 text-base font-semibold text-fg">{{ $plan?->label ?? 'No plan yet' }}
                        @if ($state !== State::NoPlan)
                            <x-lifna::badge :tone="$tone">{{ $label }}</x-lifna::badge>
                        @endif
                    </h2>
                    <p class="mt-1 text-sm text-fg-muted">{{ $planLine }}</p>
                </div>
                @if ($canManage && ($active || in_array($state, [State::NoPlan, State::Trial], true)))
                    <x-lifna::button :variant="$active ? 'secondary' : 'primary'" :href="$state === State::NoPlan ? route('workspace.setup') : route('workspace.subscription')">{{ $active ? 'Manage subscription' : 'Choose a plan' }}</x-lifna::button>
                @endif
            </div>
            <div class="grid gap-6 border-t border-line p-4 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)] sm:p-5">
                @if ($limit !== null && $limit > 0)
                    <x-lifna::progress :label="$used . ' of ' . $limit . ' ' . str('server')->plural($limit)" :value="min($used, $limit)" :max="$limit" :showValue="false" />
                @else
                    <div>
                        <p class="text-xs text-fg-muted">Servers</p>
                        <p class="mt-0.5 font-mono text-lg text-fg">{{ $used }}</p>
                    </div>
                @endif
                <div>
                    <p class="text-xs text-fg-muted">Websites</p>
                    <p class="mt-0.5 font-mono text-lg text-fg">{{ $sites }}</p>
                </div>
                <div>
                    <p class="text-xs text-fg-muted">Environments</p>
                    <p class="mt-0.5 font-mono text-lg text-fg">{{ $environments }}</p>
                </div>
            </div>
            <p class="border-t border-line px-4 py-3 text-sm text-fg-muted sm:px-5" data-billing-people>
                <span class="text-fg">{{ $peopleCount . ' ' . str('person')->plural($peopleCount) }}</span> in this workspace. Nobody is charged for by the
                seat, so inviting more changes nothing here.
            </p>
        </section>
        <div class="grid items-start gap-6 lg:grid-cols-2">
            <section aria-labelledby="lifna-h" class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" data-paid-to-lifna>
                <h2 id="lifna-h" class="border-b border-line px-4 py-3 text-sm font-semibold text-fg sm:px-5">
                    {{ $payYearly ? 'What you pay Lifna' : 'What you pay Lifna each month' }}</h2>
                @if ($lifnaRows === [])
                    <p class="px-4 py-4 text-sm text-fg-muted sm:px-5">Nothing at the moment.</p>
                @else
                    @include('workspace._rows', ['rows' => $lifnaRows])
                    <div class="flex items-baseline justify-between gap-4 border-t border-line bg-subtle/60 px-4 py-3 sm:px-5">
                        <span
                            class="text-sm font-medium text-fg">{{ $payYearly ? 'Each month, besides the yearly plan' : '' }}{{ $payYearly ? '' : (app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'Estimated, before VAT' : 'Estimated') }}</span>
                        <span
                            class="font-mono text-lg font-medium text-fg">{{ Money::full(($payYearly ? 0 : $subscriptionPence) + $lifnaServersPence) }}</span>
                    </div>
                @endif
            </section>
            <section aria-labelledby="ext-h" class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" data-paid-elsewhere>
                <h2 id="ext-h" class="border-b border-line px-4 py-3 text-sm font-semibold text-fg sm:px-5">Paid to other providers</h2>
                @if ($ownRows === [])
                    <p class="px-4 py-4 text-sm text-fg-muted sm:px-5">Domains, email and anything else you buy elsewhere are not on your Lifna invoice.</p>
                @else
                    @include('workspace._rows', ['rows' => $ownRows])
                    <p class="border-t border-line bg-subtle/60 px-4 py-3 text-sm text-fg-muted sm:px-5">These are not on your Lifna invoice.
                        @if ($canManage)
                            <x-lifna::link :href="route('workspace.infrastructure')">Add or change a cost</x-lifna::link>
                        @endif
                    </p>
                @endif
            </section>
        </div>
        @if ($workspace->paymentMethodLabel() !== null && $canManage)
            <section aria-labelledby="pay-h"
                class="flex flex-wrap items-center justify-between gap-4 rounded-card border border-line bg-surface p-4 shadow-surface sm:p-5">
                <div>
                    <h2 id="pay-h" class="text-sm font-semibold text-fg">{{ $workspace->paymentMethodLabel() }}</h2>
                    <p class="text-sm text-fg-muted">Your plan and any servers billed through Lifna are charged to this.</p>
                </div>
                <x-lifna::button variant="secondary" :href="route('workspace.billing')">Payment and billing details</x-lifna::button>
            </section>
        @endif
    </div>
</x-app-layout>
