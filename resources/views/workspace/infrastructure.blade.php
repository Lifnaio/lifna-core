@php
    use App\Services\Billing\Money;
    $hasOwnServers = collect($servers)->contains(fn($row) => !$row['through_lifna']);
    $hasUninvoiced = collect($servers)->contains(fn($row) => $row['through_lifna'] && !$row['invoiced']);
@endphp
<x-app-layout title="Infrastructure">
    @include('workspace._plan_tabs', ['current' => 'infrastructure', 'workspaceName' => $workspace->name()])
    <div class="mt-6 space-y-6">
        <p class="text-sm text-fg-muted">Who supplies each server, who bills you for it and what it costs. Servers are never part of the Lifna subscription
            price.</p>
        @if ($servers === [])
            <x-lifna::empty-state :level="2" icon="lucide:server" title="No servers yet"
                description="Add one and put as many websites on it as it has room for.">
                @if ($canManage)
                    <x-slot:action><x-lifna::button :href="route('servers.create')" icon="lucide:plus" variant="secondary">Add a server</x-lifna::button></x-slot:action>
                @endif
            </x-lifna::empty-state>
        @else
            <x-lifna::table caption="Servers and what they cost">
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Server</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Supplied by</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Billed by</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Sites</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-medium">A month</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($servers as $row)
                        @php $server = $row['server']; @endphp
                        <tr data-server-cost="{{ $server->slug }}">
                            <td data-primary class="px-4 py-3">
                                <a href="{{ route('servers.show', $server) }}"
                                    class="font-mono text-xs font-medium text-fg hover:underline hover:underline-offset-4">{{ $server->name }}</a>
                                <span
                                    class="mt-0.5 block text-xs text-fg-muted">{{ implode(' · ', array_filter([$server->provider_location, $server->provider_server_type])) }}</span>
                            </td>
                            <td data-label="Supplied by" class="px-4 py-3">
                                <span class="flex items-center gap-1.5">
                                    @if ($server->provider !== 'manual')
                                        <x-lifna::brand-logo :brand="$server->provider" size="xs" />
                                    @endif
                                    {{ $server->provider === 'manual' ? 'You' : $server->providerLabel() }}
                                </span>
                            </td>
                            <td data-label="Billed by" class="px-4 py-3">
                                {{ $row['invoiced'] ? 'Lifna' : ($row['through_lifna'] ? 'Not invoiced' : 'Your provider') }}</td>
                            <td data-label="Sites" class="px-4 py-3 font-mono text-xs">{{ $row['sites'] }}
                                @if ($row['updates'] > 0)
                                    <span
                                        class="mt-0.5 block font-sans text-fg-muted">{{ $row['updates'] . ' security update ' . str('preview')->plural($row['updates']) }}</span>
                                @endif
                            </td>
                            <td data-label="A month" class="px-4 py-3 sm:text-right">
                                @if ($row['through_lifna'])
                                    <span class="font-mono text-xs">{{ $row['invoiced'] ? Money::full($row['pence']) : 'Nothing' }}</span>
                                @elseif ($canManage)
                                    <form method="POST" action="{{ route('servers.own-cost', $server) }}" class="flex items-center gap-2 sm:justify-end">
                                        <label for="own-cost-{{ $server->id }}" class="text-xs text-fg-muted">£<span class="sr-only"> a month for
                                                {{ $server->name }}</span></label>
                                        <span class="w-32"><x-lifna::input id="own-cost-{{ $server->id }}" name="own_cost" type="number" min="0"
                                                step="0.01" inputmode="decimal" placeholder="Not known" :value="$server->own_cost_pence === null ? '' : number_format($server->own_cost_pence / 100, 2, '.', '')" /></span>
                                        <x-lifna::button size="sm" variant="secondary">Save<span class="sr-only"> cost of
                                                {{ $server->name }}</span></x-lifna::button>
                                        @csrf
                                        @method('PATCH')
                                    </form>
                                @else
                                    <span
                                        class="font-mono text-xs">{{ $server->own_cost_pence === null ? 'Not known' : Money::full($server->own_cost_pence) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
            @error('own_cost')
                <p class="text-sm text-danger-fg">{{ $message }}</p>
            @enderror
            @if ($hasUninvoiced)
                <p class="text-sm text-fg-muted">A server marked “Not invoiced” has no price recorded, so Lifna doesn’t charge you for it. Resizing it
                    records the new size’s price, and it is invoiced from then on.</p>
            @endif
            <p class="text-sm text-fg-muted">Servers billed through Lifna are charged at the provider’s
                price{{ config('lifna.plans.management_fee') ? ' plus a management fee' : ', with no fee added' }}.
                Prices in another currency are converted on the day of the invoice, so this is an
                estimate{{ app(\App\Services\Billing\PlanCatalogue::class)->chargesVat() ? ' before VAT' : '' }}.{{ $hasOwnServers ? ' A cost you enter for your own server is only for your totals.' : '' }}
            </p>
        @endif
    </div>
</x-app-layout>
