<x-guest-layout title="Simulated payment" subtitle="On a real install, this is Stripe’s own checkout. Nothing is charged here and no card is needed.">
    <dl class="divide-y divide-line rounded-card border border-line text-sm">
        <div class="flex justify-between gap-4 px-4 py-3">
            <dt class="text-fg-muted">Workspace</dt>
            <dd class="text-fg">{{ $workspace->name() }}</dd>
        </div>
        <div class="flex justify-between gap-4 px-4 py-3">
            <dt class="text-fg-muted">Plan</dt>
            <dd class="text-fg">{{ $plan->label }},
                {{ $launchMonths > 0 && $plan->launchPence ? \App\Services\Billing\Money::short($plan->launchPence) . ' a month for ' . $launchMonths . ' months, then ' . $plan->priceLabel() : ($billing === \App\Enums\BillingInterval::Year ? \App\Services\Billing\Money::short($plan->pence($billing)) . ' a year' : $plan->priceLabel()) }}
            </dd>
        </div>
    </dl>
    <form method="POST" action="{{ $action }}" class="mt-5 space-y-2">
        <x-lifna::button class="w-full" name="card" value="4242">Pay with the test card</x-lifna::button>
        <x-lifna::button class="w-full" variant="secondary" name="card" value="declined">Try a card that is declined</x-lifna::button>
        <x-lifna::button class="w-full" variant="ghost" :href="route('workspace.subscription')">Go back</x-lifna::button>
        @csrf
    </form>
</x-guest-layout>
