@php
    use App\Services\Billing\Money;
    $renews = $subscription->current_period_ends_at?->format('j M Y') ?? 'your next renewal';
    $covers = $target->servers === 1 ? 'one server' : $target->servers . ' servers';
    $title = $samePlan ? 'Switch to ' . $billing->adverb() . ' billing' : 'Move down to ' . $target->label . ($switches ? ', paid ' . $billing->adverb() : '');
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
            'From your renewal on ' . $renews . $then,
            $launch ? Money::full($target->launchPence) : Money::full($target->pence($billing)),
            app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'before VAT' : null,
        ],
        ['To pay today', null, 'Nothing', null],
    ];
    $rows = array_values(array_filter($rows));
@endphp
<x-app-layout :title="$title">
    <div class="mx-auto max-w-2xl">
        <x-lifna::page-header :title="$title" :subtitle="$mustRemove > 0 ? $target->label . ' covers ' . $covers . '. You have ' . $used . '.' : 'Check the change before it is made.'" :breadcrumbs="[['label' => 'Subscription', 'url' => route('workspace.subscription')], ['label' => $samePlan ? 'Switch' : 'Move down']]" />
        @if ($mustRemove > 0)
            <x-lifna::alert tone="neutral" title="Remove {{ $mustRemove }} {{ str('server')->plural($mustRemove) }} first">Lifna never removes a server or a
                website for you.
                Move any sites you want to keep, then disconnect or delete {{ $mustRemove }} of these.</x-lifna::alert>
            <ul class="mt-4 divide-y divide-line rounded-card border border-line bg-surface shadow-surface">
                @foreach ($servers as $row)
                    <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
                        <div>
                            <p class="font-mono text-sm font-medium text-fg">{{ $row['server']->name }}</p>
                            <p class="text-sm text-fg-muted">
                                {{ $row['through_lifna'] ? $row['server']->providerLabel() . ($row['invoiced'] ? ' · billed through Lifna' : ' · not invoiced') : 'Your own server' }}
                            </p>
                        </div>
                        <div class="flex items-center gap-4">
                            <span
                                class="text-sm text-fg-muted">{{ $row['sites'] . ' ' . str('site')->plural($row['sites']) . ', ' . $row['environments'] . ' ' . str('environment')->plural($row['environments']) . ($row['updates'] > 0 ? ', ' . $row['updates'] . ' security update ' . str('preview')->plural($row['updates']) : '') }}</span>
                            <x-lifna::button size="sm" variant="secondary" :href="route('servers.show', $row['server'])">Open<span class="sr-only">
                                    {{ $row['server']->name }}</span></x-lifna::button>
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="mt-6"><x-lifna::button variant="secondary" :href="route('workspace.subscription')">Back to plans</x-lifna::button></div>
        @else
            <section class="overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                @include('workspace._rows', ['rows' => $rows])
                <p class="border-t border-line bg-subtle/60 px-4 py-3 text-sm text-fg-muted sm:px-5">
                    {{ $samePlan
                        ? 'You keep the ' . $subscription->billing_interval->value . ' you have paid for, and the new price starts when it ends.'
                        : 'You stay on ' . ($plan?->label ?? 'your plan') . ' until then, but can’t add servers beyond what ' . $target->label . ' covers in the meantime.' }}
                </p>
            </section>
            <form method="POST" action="{{ route('workspace.subscription.change.store', $target->key) }}" class="mt-6 flex flex-wrap gap-3">
                <input type="hidden" name="billing" value="{{ $billing->value }}">
                <x-lifna::button>{{ $samePlan ? 'Switch' : 'Move down' }} on {{ $renews }}</x-lifna::button>
                <x-lifna::button variant="ghost" :href="route('workspace.subscription')">Keep {{ $plan?->label ?? 'my plan' }}</x-lifna::button>
                @csrf
            </form>
        @endif
    </div>
</x-app-layout>
