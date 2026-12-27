@php
    use App\Enums\WorkspaceBillingState as State;
    $daysLeft = $subscription?->trial_ends_at ? max(0, (int) ceil(now()->diffInDays($subscription->trial_ends_at))) : 0;
    [$tone, $label] = match ($state) {
        State::NotApplied => ['neutral', 'Older plan'],
        State::NoPlan => ['neutral', 'No plan'],
        State::Trial => ['info', 'Trial, ' . $daysLeft . ' ' . str('day')->plural($daysLeft) . ' left'],
        State::Active => $subscription?->cancels_at ? ['neutral', 'Ending'] : ['success', 'Active'],
        State::Grace => ['warning', $subscription?->past_due_since ? 'Payment due' : 'Ended'],
        State::Paused => ['danger', 'Paused'],
    };
@endphp
<x-lifna::badge :tone="$tone">{{ $label }}</x-lifna::badge>
