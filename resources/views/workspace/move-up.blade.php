@php
    use App\Services\Billing\Money;
    $renews = $subscription->current_period_ends_at?->format('j M Y');
    $launch =
        $target->launchPence !== null &&
        $launchEndsAt !== null &&
        ($subscription->current_period_ends_at === null || $launchEndsAt->gt($subscription->current_period_ends_at));
    $then = $launch ? ', then ' . Money::full($target->pricePence) . ' from ' . $launchEndsAt->format('j M Y') : '';
    $rows = [
        ['Plan', 'From ' . ($plan?->label ?? 'your plan'), $target->label, null],
        ['Managed servers', 'You use ' . $used . ' now', $subscription->servers . ' → ' . $target->servers, null],
        [
            'Monthly price',
            $renews ? 'From your renewal on ' . $renews . $then : null,
            $launch ? Money::full($target->launchPence) : Money::full($target->pricePence),
            app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'before VAT' : null,
        ],
        [
            'To pay today',
            'For the rest of this billing month',
            Money::full($preview->dueNowPence),
            $preview->taxPence > 0 ? 'includes ' . Money::full($preview->taxPence) . ' VAT' : null,
        ],
    ];
@endphp
<x-app-layout title="Move up to {{ $target->label }}">
    <div class="mx-auto max-w-2xl">
        <x-lifna::page-header title="Move up to {{ $target->label }}" subtitle="Check the change before it is made." :breadcrumbs="[['label' => 'Subscription', 'url' => route('workspace.subscription')], ['label' => 'Move up']]" />
        <section class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
            @include('workspace._rows', ['rows' => $rows])
            <p class="border-t border-line bg-subtle/60 px-4 py-3 text-sm text-fg-muted sm:px-5">
                {{ $workspace->pm_last_four ? 'Charged to ' . ucfirst($workspace->pm_type ?? 'card') . ' ending ' . $workspace->pm_last_four . '. ' : 'Charged to your saved card. ' }}The
                extra servers are available straight away. Servers are paid for separately.</p>
        </section>
        <form method="POST" action="{{ route('workspace.subscription.change.store', $target->key) }}" class="mt-6 flex flex-wrap gap-3">
            <input type="hidden" name="proration_date" value="{{ $preview->prorationDate }}">
            <x-lifna::button>{{ $preview->dueNowPence > 0 ? 'Pay ' . Money::full($preview->dueNowPence) . ' and move up' : 'Move up' }}</x-lifna::button>
            <x-lifna::button variant="ghost" :href="route('workspace.subscription')">Keep {{ $plan?->label ?? 'my plan' }}</x-lifna::button>
            @csrf
        </form>
    </div>
</x-app-layout>
