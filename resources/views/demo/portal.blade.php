@php $open = collect($invoices)->firstWhere('status', 'open'); @endphp
<x-guest-layout title="Simulated billing portal" subtitle="On a real install, this is Stripe’s own page for changing a card, paying and downloading invoices.">
    <p class="rounded-card border border-line px-4 py-3 text-sm text-fg">
        {{ $workspace->pm_last_four ? 'Visa ending ' . $workspace->pm_last_four : 'No card yet' }}</p>
    <form method="POST" action="{{ $action }}" class="mt-5 space-y-2">
        @if ($subscription?->past_due_since && $open)
            <x-lifna::button class="w-full">Pay {{ \App\Services\Billing\Money::full($open->totalPence) }}</x-lifna::button>
        @endif
        <x-lifna::button class="w-full" variant="secondary" :href="route('workspace.overview')">Back to Lifna</x-lifna::button>
        @csrf
    </form>
</x-guest-layout>
