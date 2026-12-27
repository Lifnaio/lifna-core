@php
    use App\Services\Billing\Money;
    $renews = $subscription->current_period_ends_at?->format('j M Y');
    $starts = $billing->after(now())->format('j M Y');
    $onTrial = $subscription->onTrial();
    $title = $samePlan ? 'Switch to ' . $billing->adverb() . ' billing' : 'Move up to ' . $target->label . ($switches ? ', paid ' . $billing->adverb() : '');
    $launch =
        $billing === \App\Enums\BillingInterval::Month &&
        $target->launchPence !== null &&
        $launchEndsAt !== null &&
        ($subscription->current_period_ends_at === null || $launchEndsAt->gt($subscription->current_period_ends_at));
    $then = $launch ? ', then ' . Money::full($target->pricePence) . ' from ' . $launchEndsAt->format('j M Y') : '';
    $rows = [
        $samePlan ? ['Plan', null, $target->label, null] : ['Plan', 'From ' . ($plan?->label ?? 'your plan'), $target->label, null],
        $samePlan ? null : ['Servers', 'You use ' . $used . ' now', $subscription->servers . ' → ' . $target->servers, null],
        [
            ucfirst($billing->adverb()) . ' price',
            $switches && !$onTrial
                ? 'From today, then again on ' . $starts
                : ($renews
                    ? 'From ' . ($onTrial ? 'the end of your trial on ' : 'your renewal on ') . $renews . $then
                    : null),
            $launch ? Money::full($target->launchPence) : Money::full($target->pence($billing)),
            app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'before VAT' : null,
        ],
        [
            'To pay today',
            match (true) {
                $onTrial => 'Nothing is charged before your trial ends',
                $switches => 'The first year, less what is left of the month you have paid for',
                default => 'For the rest of this billing ' . $billing->value,
            },
            Money::full($preview->dueNowPence),
            $preview->taxPence > 0 ? 'includes ' . Money::full($preview->taxPence) . ' VAT' : null,
        ],
    ];
    $rows = array_values(array_filter($rows));
    $endsLaunch = $switches && $billing === \App\Enums\BillingInterval::Year && $launchEndsAt !== null;
@endphp
<x-app-layout :title="$title">
    <div class="mx-auto max-w-2xl">
        <x-lifna::page-header :title="$title" subtitle="Check the change before it is made." :breadcrumbs="[['label' => 'Subscription', 'url' => route('workspace.subscription')], ['label' => $samePlan ? 'Switch' : 'Move up']]" />
        <section class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
            @include('workspace._rows', ['rows' => $rows])
            <p class="border-t border-line bg-subtle/60 px-4 py-3 text-sm text-fg-muted sm:px-5">
                {{ 'Charged to ' . ($workspace->paymentMethodLabel() ?? 'your saved card') . '. ' }}{{ $samePlan ? '' : 'The extra servers are available straight away. ' }}{{ $endsLaunch ? 'The launch price is for monthly payments, so it stops. ' : '' }}Servers
                are paid for separately{{ $billing === \App\Enums\BillingInterval::Year ? ', every month' : '' }}.</p>
        </section>
        <form method="POST" action="{{ route('workspace.subscription.change.store', $target->key) }}" class="mt-6 flex flex-wrap gap-3">
            <input type="hidden" name="billing" value="{{ $billing->value }}">
            <input type="hidden" name="proration_date" value="{{ $preview->prorationDate }}">
            <x-lifna::button>{{ $preview->dueNowPence > 0 ? 'Pay ' . Money::full($preview->dueNowPence) . ($samePlan ? ' and switch' : ' and move up') : ($samePlan ? 'Switch to ' . $billing->adverb() : 'Move up') }}</x-lifna::button>
            <x-lifna::button variant="ghost" :href="route('workspace.subscription')">Keep {{ $plan?->label ?? 'my plan' }}</x-lifna::button>
            @csrf
        </form>
    </div>
</x-app-layout>
