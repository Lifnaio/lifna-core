@php
    $workspaceName = $workspaceName ?? 'your workspace';
@endphp
<x-lifna::page-header title="Usage and billing" :subtitle="'What every site in ' . $workspaceName . ' is using this month, what it is likely to cost, and how you pay.'">
    @if ($portalAvailable)
        <x-slot:actions>
            <form method="POST" action="{{ route('workspace.billing.portal') }}">
                <x-lifna::button variant="secondary"><x-lifna::brand-logo brand="stripe" size="sm" class="-ml-0.5" />Manage billing in Stripe</x-lifna::button>
                @csrf
            </form>
        </x-slot:actions>
    @endif
</x-lifna::page-header>
<x-lifna::tabs label="Usage and billing sections">
    <x-lifna::tab :href="route('workspace.usage')" :active="$current === 'usage'">This month</x-lifna::tab>
    <x-lifna::tab :href="route('workspace.billing')" :active="$current === 'billing'">Invoices and payment</x-lifna::tab>
</x-lifna::tabs>
@if ($moveReady ?? false)
    <x-lifna::alert tone="info" class="mt-6" title="Your move to a workspace plan is ready">Your per-site plan carries on until you start the new one.
        <x-slot:actions><x-lifna::button size="sm" :href="route('workspace.subscription')">See the plans</x-lifna::button></x-slot:actions>
    </x-lifna::alert>
@endif
@if (session('error'))
    <x-lifna::alert tone="danger" class="mt-6">{{ session('error') }}</x-lifna::alert>
@endif
