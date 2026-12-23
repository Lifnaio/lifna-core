@php
    use App\Services\Billing\Money;
    $th = 'px-4 py-2.5 font-medium';
    $states = [
        'active' => 'Active',
        'trial' => 'On trial',
        'grace' => 'Payment due or ended',
        'paused' => 'Paused',
        'no_plan' => 'No plan',
        'not_applied' => 'Older plan',
    ];
@endphp
<x-app-layout title="Workspaces (Admin)">
    <x-lifna::page-header title="Billing" subtitle="Every personal and team workspace, what it subscribes to and what needs attention." />
    @include('admin.partials.tabs', ['group' => 'billing'])
    @unless ($billingEnabled)
        <x-lifna::alert tone="info" class="mb-6" title="Workspace plans are switched off">Nobody can subscribe and nothing is limited. Turn them on with <code
                class="font-mono text-xs">LIFNA_WORKSPACE_BILLING_ENABLED</code>.</x-lifna::alert>
    @endunless
    <x-lifna::stats :items="[
        ['label' => 'Active', 'value' => (string) ($counts['active'] ?? 0)],
        ['label' => 'On trial', 'value' => (string) ($counts['trial'] ?? 0)],
        ['label' => 'Payment due or ended', 'value' => (string) ($counts['grace'] ?? 0)],
        ['label' => 'Paused', 'value' => (string) ($counts['paused'] ?? 0)],
        ['label' => 'Subscriptions a month', 'value' => Money::short((int) $monthlyPence)],
    ]" />
    <form method="GET" class="my-4 flex flex-wrap items-end gap-2">
        <x-lifna::input type="search" name="q" :value="$filters['q'] ?? ''" placeholder="Name or email" aria-label="Search workspaces" class="sm:w-64" />
        <div class="w-48">
            <x-lifna::select name="status" aria-label="Status">
                <option value="">All statuses</option>
                @foreach ($states as $value => $text)
                    <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $text }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <div class="w-36">
            <x-lifna::select name="plan" aria-label="Plan">
                <option value="">All plans</option>
                @foreach ($plans as $plan)
                    <option value="{{ $plan->key }}" @selected(($filters['plan'] ?? '') === $plan->key)>{{ $plan->label }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <x-lifna::button variant="secondary">Filter</x-lifna::button>
    </form>
    @if ($rows->isEmpty())
        <x-lifna::empty-state icon="lucide:layers" title="No workspaces match" description="Workspaces appear here once they have a server or a plan." />
    @else
        <x-lifna::table caption="Workspaces">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    @foreach (['Workspace', 'Plan', 'Status', 'Servers', 'Servers through Lifna', 'Renews'] as $heading)
                        <th scope="col" class="{{ $th }}">{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($rows as $row)
                    @php
                        $subscription = $row['subscription'];
                        $renews = match (true) {
                            $subscription === null => '–',
                            $subscription->past_due_since !== null => 'Unpaid since ' . $subscription->past_due_since->format('j M'),
                            $subscription->endedOn() !== null => 'Ended ' . $subscription->endedOn()->format('j M'),
                            $subscription->cancels_at !== null => 'Ends ' . $subscription->cancels_at->format('j M'),
                            !$subscription->isPaid() => 'Ends ' . $subscription->trial_ends_at?->format('j M'),
                            default => $subscription->current_period_ends_at?->format('j M Y') ?? '–',
                        };
                    @endphp
                    <tr data-workspace="{{ $row['workspace']->id }}">
                        <td data-primary class="px-4 py-3">
                            <a href="{{ route('admin.workspaces.show', $row['workspace']) }}"
                                class="font-medium text-fg hover:underline hover:underline-offset-4">{{ $row['workspace']->name() }}</a>
                            <span class="block text-xs text-fg-muted">{{ $row['workspace']->team_id ? 'Team' : 'Personal' }}</span>
                        </td>
                        <td data-label="Plan" class="px-4 py-3 text-fg">{{ $row['plan']?->label ?? '–' }}</td>
                        <td data-label="Status" class="px-4 py-3">@include('admin.workspaces._state', ['state' => $row['state'], 'subscription' => $subscription])</td>
                        <td data-label="Servers" class="px-4 py-3 font-mono text-xs">
                            {{ $row['used'] . ($row['workspace']->approved_servers ?? $subscription?->servers ? ' of ' . ($row['workspace']->approved_servers ?? $subscription->servers) : '') }}
                        </td>
                        <td data-label="Servers through Lifna" class="px-4 py-3 font-mono text-xs">{{ Money::full($row['lifnaServersPence']) }}</td>
                        <td data-label="Renews" class="px-4 py-3 text-fg-muted">{{ $renews }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <div class="mt-4">{{ $rows->links() }}</div>
    @endif
</x-app-layout>
