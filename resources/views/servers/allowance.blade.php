@php
    use App\Enums\WorkspaceBillingState as State;
    use App\Services\Billing\Money;
    $paused = $state === State::Paused;
    $paid = $subscription !== null && $subscription->isPaid() && !$subscription->hasEnded();
    $canGrow = !$paused && $larger !== null && $larger->key !== $subscription?->plan_key;
    $free = $roomiest?->usagePercent('memory') !== null ? 100 - $roomiest->usagePercent('memory') : null;
@endphp
<x-app-layout title="Add a server">
    <div class="mx-auto max-w-3xl" data-allowance-reached>
        <x-lifna::page-header :title="$paused ? 'New servers are paused' : 'Your plan’s servers are all in use'" :subtitle="$reason" :breadcrumbs="[['label' => 'Servers', 'url' => route('servers.index')], ['label' => 'Add a server']]" />
        <section class="grid gap-6 rounded-card border border-line bg-surface p-5 shadow-surface sm:grid-cols-2">
            <div>
                @if ($paused)
                    <h2 class="text-sm font-semibold text-fg">Put the plan right</h2>
                    <p class="mt-1 text-sm text-fg-muted">Servers can be added again as soon as it is.</p>
                    <x-lifna::button class="mt-4" :href="route('workspace.overview')">Go to billing</x-lifna::button>
                @elseif ($canGrow)
                    <h2 class="text-sm font-semibold text-fg">Move up to {{ $larger->label }}</h2>
                    <p class="mt-1 text-sm text-fg-muted">
                        {{ $larger->serversLabel() }}{{ $larger->price() ? ' for ' . $larger->price() . ' a month' . ($paid ? ', instead of ' . Money::short($subscription->price_pence) : '') : '' }}.
                        You see what is due today before you confirm.</p>
                    <x-lifna::button class="mt-4" :href="$paid ? route('workspace.subscription.change', $larger->key) : route('workspace.subscription')">{{ $paid ? 'See the change' : 'See plans' }}</x-lifna::button>
                @else
                    <h2 class="text-sm font-semibold text-fg">Need more servers?</h2>
                    <p class="mt-1 text-sm text-fg-muted">You have as many as our largest plan covers. We can agree a larger allowance with you.</p>
                    <x-lifna::button class="mt-4" :href="route('support.create')">Talk to us</x-lifna::button>
                @endif
            </div>
            <div class="border-t border-line pt-6 sm:border-l sm:border-t-0 sm:pl-6 sm:pt-0">
                <h2 class="text-sm font-semibold text-fg">{{ $paused ? 'What still works' : 'Or use a server you have' }}</h2>
                <p class="mt-1 text-sm text-fg-muted">
                    {{ $paused ? 'Your websites, backups and security checks carry on, and you can deploy.' : 'You can still add websites and deploy.' . ($roomiest ? ' ' . $roomiest->name . ' has the most room, with ' . $free . '% of its memory free.' : '') }}
                </p>
                @unless ($paused)
                    <x-lifna::button class="mt-4" variant="secondary" :href="route('sites.create', array_filter(['hosting' => 'dedicated', 'server' => $roomiest?->id]))">New site</x-lifna::button>
                @endunless
            </div>
        </section>
        <h2 class="mb-3 mt-8 text-sm font-semibold text-fg">Servers that count towards your plan</h2>
        <x-lifna::table caption="Servers that count towards your plan">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Server</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Sites</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Memory</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($servers as $row)
                    @php $server = $row['server']; @endphp
                    <tr>
                        <td data-primary class="px-4 py-3">
                            <a href="{{ route('servers.show', $server) }}"
                                class="font-mono text-xs font-medium text-fg hover:underline hover:underline-offset-4">{{ $server->name }}</a>
                            <span class="mt-0.5 flex items-center gap-1.5 text-xs text-fg-muted">
                                @if ($server->provider !== 'manual')
                                    <x-lifna::brand-logo :brand="$server->provider" size="xs" />
                                @endif
                                {{ $server->provider === 'manual' ? 'Your own server' : $server->providerLabel() }}
                            </span>
                        </td>
                        <td data-label="Status" class="px-4 py-3"><x-server-state :server="$server" /></td>
                        <td data-label="Sites" class="px-4 py-3 font-mono text-xs">{{ $row['sites'] }}</td>
                        <td data-label="Memory" class="px-4 py-3 font-mono text-xs">
                            {{ $server->usagePercent('memory') === null ? 'No data yet' : $server->usagePercent('memory') . '%' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
        <p class="mt-3 text-sm text-fg-muted">A server being created counts too, and so does one that is offline. Disconnecting or deleting a server frees its
            place.</p>
    </div>
</x-app-layout>
