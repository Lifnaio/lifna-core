@php
    $paid = $subscription !== null && $subscription->isPaid() && !$subscription->hasEnded();
    $largest = collect($plans)->last();
    $agreed = $workspace->approved_servers !== null || $workspace->approved_price_pence !== null;
@endphp
<x-app-layout title="Subscription">
    @include('workspace._plan_tabs', ['current' => 'subscription', 'workspaceName' => $workspace->name()])
    <div class="mt-6 space-y-8">
        @include('workspace._notice')
        @if ($agreed)
            <x-lifna::alert tone="info" title="Lifna has agreed terms with you" data-agreed-terms>
                {{ implode(
                    ' ',
                    array_filter([
                        $workspace->approved_servers !== null ? 'You can have up to ' . $workspace->approved_servers . ' servers, whichever plan you are on.' : null,
                        $workspace->approved_price_pence !== null
                            ? 'Your price is ' . \App\Services\Billing\Money::short($workspace->approved_price_pence) . ' a month.'
                            : null,
                    ]),
                ) }}
            </x-lifna::alert>
        @endif
        @unless ($checkoutOpen)
            <x-lifna::alert tone="info" title="Plans aren’t open yet" data-plans-closed>You can see what each one costs, but you can’t choose one today. Nothing
                changes for your sites or servers.</x-lifna::alert>
        @endunless
        <section aria-labelledby="plans-h">
            <h2 id="plans-h" class="text-sm font-semibold text-fg">Plans</h2>
            <p class="mb-3 mt-1 text-sm text-fg-muted">Every plan has the same features, for everyone in your workspace and as many websites as your servers can
                run.
                They differ in how many servers they include.</p>
            @include('workspace._billing_switch', ['route' => 'workspace.subscription'])
            @includeWhen($checkoutOpen && !$paid && $canManage, 'workspace._agree')
            @include('workspace._plans', [
                'paidEvery' => $paid ? $subscription->billing_interval : $billing,
                'trialing' => $paid && $subscription->onTrial(),
                'current' => $paid ? $subscription->plan_key : null,
                'currentServers' => $paid ? $subscription->servers : 0,
                'used' => $workspace->approved_servers !== null ? 0 : $used,
                'launchMonths' => $paid ? 0 : $launchMonths,
                'freeDays' => !$paid && $trialNeedsCard ? $trialDays : 0,
                'locked' =>
                    $paid && ($subscription->next_plan_key !== null || $subscription->past_due_since !== null || $subscription->cancels_at !== null),
            ])
            <p class="mt-3 text-sm text-fg-muted">{{ $taxNote ? $taxNote . ' ' : '' }}Servers are paid for separately.
                @if ($largest)
                    Need more than {{ $largest->servers }} servers? <x-lifna::link :href="route('support.create')">Talk to us</x-lifna::link>
                @endif
            </p>
            @if ($checkoutOpen && $trialDays > 0 && $trialNeedsCard && $canManage)
                <p class="mt-3 text-sm text-fg" data-trial-terms>Your first {{ $trialDays }} days of the plan are free. We take a card now and charge the
                    plan
                    to it
                    from {{ now()->addDays($trialDays)->format('j M Y') }}, unless you cancel before then. A server Lifna creates for you isn't part of the
                    trial: it is charged to
                    the same card from the day it is
                    created.{{ $launchMonths > 0 && $billing === \App\Enums\BillingInterval::Month ? ' The first ' . $launchMonths . ' payments for the plan are at the launch price.' : '' }}
                </p>
            @endif
            @if ($trialDays > 0 && !$trialNeedsCard && $canManage)
                <x-lifna::button form="choose-plan" :formaction="route('workspace.subscription.trial')" variant="secondary" class="mt-4">Try
                    {{ $plans[0]->label }} free for {{ $trialDays }} days</x-lifna::button>
            @endif
            @unless ($canManage)
                <p class="mt-3 text-sm text-fg-muted">An owner or admin of {{ $workspace->name() }} can change the plan.</p>
            @endunless
        </section>
        <section aria-labelledby="history-h">
            <h2 id="history-h" class="mb-3 text-sm font-semibold text-fg">Changes to your subscription</h2>
            @if ($history->isEmpty())
                <p class="rounded-card border border-line bg-surface p-4 text-sm text-fg-muted shadow-surface">Nothing yet.</p>
            @else
                <x-lifna::table caption="Changes to your subscription">
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Date</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Change</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">By</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($history as $event)
                            <tr>
                                <td data-label="Date" class="px-4 py-3 text-fg-muted">{{ $event->created_at?->format('j M Y') }}</td>
                                <td data-primary class="px-4 py-3 text-fg">{{ $event->summary }}</td>
                                <td data-label="By" class="px-4 py-3 text-fg-muted">{{ $event->user?->name ?? 'Automatic' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            @endif
        </section>
        @if ($paid && $canCancel && $subscription->cancels_at === null)
            <section class="flex flex-wrap items-center justify-between gap-4 border-t border-line pt-6">
                <div>
                    <h2 class="text-sm font-semibold text-fg">Cancel subscription</h2>
                    <p class="text-sm text-fg-muted">Your websites and servers are not deleted.</p>
                </div>
                <x-lifna::button variant="secondary" :href="route('workspace.subscription.cancel')">Cancel subscription</x-lifna::button>
            </section>
        @endif
    </div>
</x-app-layout>
