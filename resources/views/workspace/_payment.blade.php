{{-- The card on file. Card numbers are typed into Stripe's own frame and never reach Lifna. --}}
@php
    $label = $workspace->paymentMethodLabel();
@endphp
<section class="rounded-card border border-line bg-surface shadow-surface" aria-labelledby="card-h"
    @if ($cardFormKey) data-card-form data-key="{{ $cardFormKey }}" data-start="{{ route('workspace.billing.card') }}" data-saved="{{ route('workspace.billing.card.saved') }}" @endif>
    <div class="flex flex-wrap items-center justify-between gap-4 p-4 sm:p-5">
        <div>
            <h2 id="card-h" class="text-sm font-semibold text-fg">{{ $label ?? 'No card yet' }}</h2>
            <p class="text-sm text-fg-muted">
                @if (!$workspace->stripe_id)
                    You add a card and billing details when you choose a plan.
                @elseif ($label === null)
                    Add a card to pay for your plan and any servers billed through Lifna.
                @else
                    {{ $details?->cardExpires ? "Expires {$details->cardExpires}. " : '' }}Your plan and any servers billed through Lifna are charged to it.
                @endif
            </p>
        </div>
        @if (!$workspace->stripe_id)
            <x-lifna::button variant="secondary" :href="route('workspace.subscription')">Choose a plan</x-lifna::button>
        @elseif ($cardFormKey)
            <x-lifna::button type="button" variant="secondary" data-card-open aria-expanded="false"
                aria-controls="card-form">{{ $label === null ? 'Add a card' : 'Change card' }}</x-lifna::button>
        @else
            <form method="POST" action="{{ route('workspace.subscription.portal') }}"><x-lifna::button
                    variant="secondary">{{ $label === null ? 'Add a card' : 'Change card' }}</x-lifna::button>@csrf</form>
        @endif
    </div>
    @if ($cardFormKey)
        <form id="card-form" class="hidden border-t border-line p-4 sm:p-5">
            <div class="max-w-lg">
                <div data-card-fields class="min-h-32" aria-busy="true"></div>
                <p data-card-error role="alert" class="mt-3 hidden text-sm text-danger-fg"></p>
                <p class="mt-3 text-xs text-fg-muted">Stripe keeps your card, and Lifna never sees its number. By saving it you allow Lifna to charge it for
                    your plan and
                    servers until you change it or cancel.</p>
                <div class="mt-4 flex gap-2">
                    <x-lifna::button data-card-save disabled>Save card</x-lifna::button>
                    <x-lifna::button type="button" variant="ghost" data-card-cancel>Cancel</x-lifna::button>
                </div>
            </div>
        </form>
    @endif
</section>
@if ($cardFormKey)
    @vite('resources/js/card-form.js')
@endif
