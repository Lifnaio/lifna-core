@php
    $told =
        $servers !== null
            ? 'Based on the calculator: ' . $servers . ' ' . str('server')->plural($servers) . '. Change anything you like.'
            : 'Pick by how many servers you want Lifna to manage. You can change it later.';
@endphp
<x-app-layout title="Set up Lifna">
    <div class="mx-auto max-w-3xl">
        <x-lifna::steps :steps="['Workspace', 'Plan', 'Server', 'Website']" :current="1" class="mb-8" label="Setting up" />
        <x-lifna::page-header :title="$checkoutOpen ? 'Choose a plan' : 'Plans'" :subtitle="$checkoutOpen ? $told : 'What each plan will cost once they open.'" />
        @unless ($checkoutOpen)
            <x-lifna::alert tone="info" title="Plans aren’t open yet" class="mb-6" data-plans-closed>You can see what each one costs, but you can’t choose one
                today. Nothing is charged, and any sites you have keep running.</x-lifna::alert>
        @endunless
        @include('workspace._billing_switch', ['route' => 'workspace.setup'])
        @includeWhen($checkoutOpen && $canManage, 'workspace._agree')
        @include('workspace._plans', ['suggestedKey' => $suggested?->key, 'freeDays' => $trialNeedsCard ? $trialDays : 0, 'used' => $used])
        @if ($checkoutOpen && $trialDays > 0 && $trialNeedsCard && $canManage)
            <p class="mt-4 text-sm text-fg" data-trial-terms>Your first {{ $trialDays }} days of the plan are free. We take a card now and charge the plan to
                it
                from {{ now()->addDays($trialDays)->format('j M Y') }}, unless you cancel before then. A server Lifna creates for you isn't part of the trial:
                it is charged to
                the same card from the day it is
                created.{{ $launchMonths > 0 && $billing === \App\Enums\BillingInterval::Month ? ' The first ' . $launchMonths . ' payments for the plan are at the launch price.' : '' }}
            </p>
        @endif
        @if ($trialDays > 0 && !$trialNeedsCard && $trialPlan && $canManage)
            <section class="mt-6 flex flex-wrap items-center justify-between gap-4 rounded-card border border-line bg-surface p-5 shadow-surface"
                data-trial-offer>
                <div class="max-w-md">
                    <h2 class="font-semibold text-fg">Or try {{ $trialPlan->label }} free for {{ $trialDays }} days</h2>
                    <p class="mt-1 text-sm text-fg-muted">No card needed. On {{ now()->addDays($trialDays)->format('j M Y') }} the trial ends and nothing is
                        charged unless you choose a plan.
                        Servers are not part of the trial.</p>
                </div>
                <x-lifna::button form="choose-plan" :formaction="route('workspace.subscription.trial')" :variant="$suggested && $suggested->key !== $trialPlan->key ? 'secondary' : 'primary'">Start a {{ $trialDays }}-day
                    trial</x-lifna::button>
            </section>
        @endif
        <p class="mt-4 text-sm text-fg-muted">For {{ $workspace->name() }}. {{ $taxNote ? $taxNote . ' ' : '' }}Servers are paid for separately.
            {{ $canManage || !$checkoutOpen ? '' : 'An owner or admin has to choose the plan.' }} <x-lifna::link :href="route('sites.index')">Look around
                first</x-lifna::link></p>
    </div>
</x-app-layout>
