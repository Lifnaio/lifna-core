@php
    $told =
        $servers !== null
            ? 'Based on the calculator: ' . $servers . ' ' . str('server')->plural($servers) . '. Change anything you like.'
            : 'Pick by how many servers you want Lifna to manage. You can change it later.';
@endphp
<x-app-layout title="Set up Lifna">
    <div class="mx-auto max-w-3xl">
        <x-lifna::steps :steps="['Workspace', 'Plan', 'Server', 'Website']" :current="1" class="mb-8" label="Setting up" />
        <x-lifna::page-header title="Choose a plan" :subtitle="$told" />
        @include('workspace._plans', ['suggestedKey' => $suggested?->key])
        @if ($trialDays > 0 && $trialPlan && $canManage)
            <section class="mt-6 flex flex-wrap items-center justify-between gap-4 rounded-card border border-line bg-surface p-5 shadow-surface"
                data-trial-offer>
                <div class="max-w-md">
                    <h2 class="font-semibold text-fg">Or try {{ $trialPlan->label }} free for {{ $trialDays }} days</h2>
                    <p class="mt-1 text-sm text-fg-muted">No card needed. On {{ now()->addDays($trialDays)->format('j M Y') }} the trial ends and nothing is
                        charged unless you choose a plan.
                        You pay for your server as usual.</p>
                </div>
                <form method="POST" action="{{ route('workspace.subscription.trial') }}"><x-lifna::button :variant="$suggested && $suggested->key !== $trialPlan->key ? 'secondary' : 'primary'">Start a {{ $trialDays }}-day
                        trial</x-lifna::button>@csrf</form>
            </section>
        @endif
        <p class="mt-4 text-sm text-fg-muted">For {{ $workspace->name() }}. {{ $taxNote ? $taxNote . ' ' : '' }}Servers are paid for separately.
            {{ $canManage ? '' : 'An owner or admin has to choose the plan.' }} <x-lifna::link :href="route('sites.index')">Look around first</x-lifna::link></p>
    </div>
</x-app-layout>
