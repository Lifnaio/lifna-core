@php
    use App\Services\Billing\Money;
    $facts = [
        [
            'Plan',
            $plan?->label ?? 'None',
            $subscription ? Money::full($subscription->price_pence) : '–',
            $subscription
                ? (app(\App\Services\Billing\PlanCatalogue::class)->chargesVat()
                    ? $subscription->billing_interval->per() . ', before VAT'
                    : $subscription->billing_interval->per())
                : null,
        ],
        [
            'Discount',
            $deal ? $deal->label() . ($deal->ends_at ? ', until ' . $deal->ends_at->format('j M Y') : ', no end date') : 'None',
            $deal && $listPence > 0 ? Money::full($subscriptionPence - $listPence) : '–',
            null,
        ],
        ['Servers', 'Counting ones being created or offline', $used . ($limit !== null ? ' of ' . $limit : ''), null],
        ['Websites and environments', 'Never limited', $sites . ' / ' . $environments, null],
        ['Servers billed through Lifna', $lifnaServers . ' ' . str('server')->plural($lifnaServers), Money::full($lifnaServersPence), 'a month, estimated'],
    ];
@endphp
<x-app-layout title="{{ $workspace->name() }} (Admin)">
    <x-lifna::page-header :title="$workspace->name()" :breadcrumbs="[['label' => 'Workspaces', 'url' => route('admin.workspaces')], ['label' => $workspace->name()]]">
        <x-slot:meta>
            <span>{{ $workspace->team_id ? 'Team' : 'Personal' }}</span>
            @include('admin.workspaces._state')
            @if ($pausesAt)
                <span>{{ $pausesAt->isFuture() ? 'Changes pause on ' : 'Changes paused since ' }}{{ $pausesAt->format('j M Y') }}</span>
            @endif
        </x-slot:meta>
        @if ($subscription?->isPaid())
            <x-slot:actions>
                <form method="POST" action="{{ route('admin.workspaces.sync', $workspace) }}"><x-lifna::button variant="secondary" icon="lucide:refresh-cw">Check
                        with Stripe</x-lifna::button>@csrf</form>
            </x-slot:actions>
        @endif
    </x-lifna::page-header>
    <div class="grid items-start gap-6 lg:grid-cols-2">
        <section class="overflow-hidden rounded-card border border-line bg-surface shadow-surface" aria-labelledby="facts-h">
            <h2 id="facts-h" class="border-b border-line px-4 py-3 text-sm font-semibold text-fg sm:px-5">Now</h2>
            @include('workspace._rows', ['rows' => $facts])
            @if ($subscription?->stripe_subscription_id)
                <p class="break-all border-t border-line bg-subtle/60 px-4 py-3 font-mono text-xs text-fg-muted sm:px-5">
                    {{ $subscription->stripe_subscription_id }}</p>
            @endif
        </section>
        <x-lifna::card :level="2" title="Agreed terms" subtitle="For one customer only. Leave both empty to use the plan as it is sold.">
            @if ($approvedBy)
                <p class="mb-4 text-sm text-fg-muted">Last set by {{ $approvedBy->name }}: {{ $workspace->approval_reason }}</p>
            @endif
            <form method="POST" action="{{ route('admin.workspaces.terms', $workspace) }}" class="space-y-4">
                <div>
                    <x-lifna::label for="servers">Servers</x-lifna::label>
                    <x-lifna::input id="servers" name="servers" type="number" min="1" :value="old('servers', $workspace->approved_servers)" :error="$errors->get('servers')" />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <x-lifna::label
                            for="price">{{ app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? 'Price a month, £ before VAT' : 'Price a month, £' }}</x-lifna::label>
                        <x-lifna::input id="price" name="price" type="number" step="0.01" min="0.5" :value="old('price', $workspace->approved_price_pence ? number_format($workspace->approved_price_pence / 100, 2, '.', '') : '')" :error="$errors->get('price')" />
                    </div>
                    <div>
                        <x-lifna::label for="stripe_price_id">Its price in Stripe</x-lifna::label>
                        <x-lifna::input id="stripe_price_id" name="stripe_price_id" placeholder="price_…" :value="old('stripe_price_id', $workspace->approved_stripe_price_id)" :error="$errors->get('stripe_price_id')" />
                    </div>
                </div>
                <div>
                    <x-lifna::label for="reason">Why</x-lifna::label>
                    <x-lifna::input id="reason" name="reason" required maxlength="255" :value="old('reason')" :error="$errors->get('reason')" />
                </div>
                <x-lifna::button>Save terms</x-lifna::button>
                @csrf
                @method('PUT')
            </form>
        </x-lifna::card>
    </div>
    @if ($servers !== [])
        <h2 class="mb-3 mt-8 text-sm font-semibold text-fg">Servers</h2>
        <x-lifna::table caption="Servers">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    @foreach (['Server', 'Supplied by', 'Status', 'Sites', 'A month'] as $heading)
                        <th scope="col" class="px-4 py-2.5 font-medium">{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($servers as $row)
                    <tr>
                        <td data-primary class="px-4 py-3 font-mono text-xs">{{ $row['server']->name }}</td>
                        <td data-label="Supplied by" class="px-4 py-3">
                            {{ $row['server']->provider === 'manual' ? 'The customer' : $row['server']->providerLabel() . ', through Lifna' }}</td>
                        <td data-label="Status" class="px-4 py-3"><x-server-state :server="$row['server']" /></td>
                        <td data-label="Sites" class="px-4 py-3 font-mono text-xs">{{ $row['sites'] }}</td>
                        <td data-label="A month" class="px-4 py-3 font-mono text-xs">{{ $row['pence'] === null ? '–' : Money::full($row['pence']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
    @endif
    <h2 class="mb-3 mt-8 text-sm font-semibold text-fg">History</h2>
    @if ($history->isEmpty())
        <p class="rounded-card border border-line bg-surface p-4 text-sm text-fg-muted shadow-surface">Nothing yet.</p>
    @else
        <ul class="divide-y divide-line rounded-card border border-line bg-surface text-sm shadow-surface">
            @foreach ($history as $event)
                <li class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 px-4 py-3">
                    <span class="text-fg">{{ $event->summary }}</span>
                    <span class="text-fg-muted">{{ $event->user?->name ?? 'Automatic' }}, {{ $event->created_at?->format('j M Y, H:i') }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</x-app-layout>
