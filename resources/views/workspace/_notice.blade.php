{{-- What needs attention on the plan. Says what keeps running before what stops. --}}
@php
    use App\Enums\WorkspaceBillingState as State;
    $unpaid = $subscription?->past_due_since !== null;
    $trialOver = $subscription !== null && !$subscription->isPaid();
    $pauseDate = $pausesAt?->format('j M Y');
    $stays = 'Your websites, scheduled jobs, backups, security checks and certificates carry on, and you can still deploy.';
@endphp
@if ($workspace->moving_user_id !== null)
    <x-lifna::alert tone="info" data-billing-notice="move" title="Your move to a workspace plan is ready">
        Choose a plan below to replace your per-site plan.
        {{ $workspace->plan_starts_at?->isFuture() ? 'You are not charged for it until ' . $workspace->plan_starts_at->format('j M Y') . ', when the days you have already paid for run out. ' : '' }}Your
        websites, domains and backups stay as they are.
    </x-lifna::alert>
@endif
@if ($state === State::Grace)
    <x-lifna::alert tone="warning" data-billing-notice="grace" :title="$unpaid ? 'Your last payment did not go through' : ($trialOver ? 'Your trial has ended' : 'Your plan has ended')">
        {{ $stays }} From {{ $pauseDate }}, adding servers, websites and environments and automatic deployments pause until
        {{ $unpaid ? 'the invoice is paid' : 'you choose a plan' }}.
        @if ($canManage)
            <x-slot:actions>
                @if ($unpaid)
                    <x-lifna::button size="sm" :href="route('workspace.billing')">Pay or update card</x-lifna::button>
                @else
                    <x-lifna::button size="sm" :href="route('workspace.subscription')">Choose a plan</x-lifna::button>
                @endif
            </x-slot:actions>
        @endif
    </x-lifna::alert>
@elseif ($state === State::Paused)
    <x-lifna::alert tone="danger" data-billing-notice="paused" :title="$unpaid ? 'Changes are paused until your invoice is paid' : 'Changes are paused until you choose a plan'">
        {{ $stays }} You can’t add servers, websites or environments, and pushes don’t deploy on their own.
        @if ($canManage)
            <x-slot:actions>
                @if ($unpaid)
                    <x-lifna::button size="sm" :href="route('workspace.billing')">Pay or update card</x-lifna::button>
                @else
                    <x-lifna::button size="sm" :href="route('workspace.subscription')">Choose a plan</x-lifna::button>
                @endif
            </x-slot:actions>
        @endif
    </x-lifna::alert>
@elseif ($subscription?->cancels_at !== null)
    <x-lifna::alert tone="neutral" data-billing-notice="cancelled" title="Your plan ends on {{ $subscription->cancels_at->format('j M Y') }}">
        You are not charged again. Nothing is deleted when it ends.
        @if ($canManage)
            <x-slot:actions>
                <form method="POST" action="{{ route('workspace.subscription.keep') }}"><x-lifna::button size="sm" variant="secondary">Keep my
                        plan</x-lifna::button>@csrf</form>
            </x-slot:actions>
        @endif
    </x-lifna::alert>
@elseif ($nextPlan !== null && $subscription?->next_plan_at !== null)
    <x-lifna::alert tone="neutral" data-billing-notice="moving-down"
        title="You {{ $nextPlan->key === $subscription->plan_key ? 'switch to ' . $subscription->next_billing_interval?->adverb() . ' billing' : 'move to ' . $nextPlan->label . ($subscription->switchesInterval() ? ', paid ' . $subscription->next_billing_interval?->adverb() . ',' : '') }} on {{ $subscription->next_plan_at->format('j M Y') }}">
        {{ $nextPlan->servers < $subscription->servers ? 'Until then you can’t add servers beyond the ' . $nextPlan->servers . ' it covers.' : 'Your plan stays as it is until then.' }}
        @if ($canManage)
            <x-slot:actions>
                <form method="POST" action="{{ route('workspace.subscription.keep') }}"><x-lifna::button size="sm" variant="secondary">Stay
                        {{ $nextPlan->key === $subscription->plan_key ? 'on ' . $subscription->billing_interval->adverb() . ' billing' : 'on ' . $plan?->label }}</x-lifna::button>@csrf
                </form>
            </x-slot:actions>
        @endif
    </x-lifna::alert>
@endif
