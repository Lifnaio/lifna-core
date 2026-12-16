<x-app-layout title="Servers (Admin)">
    <x-page-header title="Servers" subtitle="The shared pool that hosts customers' sites, and the dedicated servers customers run on." icon="lucide:server">
        <x-slot:actions>
            <x-button :href="route('admin.servers.create')" icon="lucide:plus">Add a Pod</x-button>
        </x-slot:actions>
    </x-page-header>

    @if (!$podsEnabled)
        <x-alert tone="warning" title="Pods are turned off" class="mb-4">
            Set <code class="font-mono">LIFNA_POD_ENABLED=true</code> to add Pods.
            @if (\App\Services\LocalDocker::enabled())
                Until then every site runs on this host.
            @else
                This host can't run sites, so no new site can be created until a Pod is connected.
            @endif
        </x-alert>
    @endif

    @if (session('install_command'))
        <x-card title="Connect your server" subtitle="Run this once as root on an Ubuntu 22.04 or 24.04 server. The token in it works once." class="mb-4">
            <pre data-install-command class="overflow-x-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100 font-mono whitespace-pre-wrap break-all">{{ session('install_command') }}</pre>
        </x-card>
    @endif

    <div class="space-y-6">
        @if ($orders->isNotEmpty())
            <x-card tone="accent" padding="p-0">
                <div class="flex items-center gap-3 border-b border-slate-100 px-5 py-4">
                    <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-purple-100 text-purple-700"><iconify-icon class="text-lg"
                            icon="lucide:shopping-bag"></iconify-icon></span>
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">Dedicated server orders</h2>
                        <p class="text-xs text-slate-500">Approving creates the server at the provider on Lifna's account. It joins Lifna by itself.</p>
                    </div>
                </div>
                <ul class="divide-y divide-slate-100">
                    @foreach ($orders as $server)
                        <li class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center" data-order="{{ $server->slug }}">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-semibold text-slate-900">{{ $server->name }}
                                    <span class="font-normal text-slate-500">for {{ $server->agency?->name ?? $server->user?->name }}</span>
                                </p>
                                <p class="text-xs text-slate-500">
                                    {{ $server->providerLabel() }} · <span class="font-mono">{{ $server->provider_server_type }}</span> ·
                                    {{ $server->provider_location }} · ordered {{ $server->ordered_at?->diffForHumans() }}
                                </p>
                            </div>
                            @if ($server->monthly_price_pence)
                                <p class="text-sm text-slate-700"><strong
                                        class="font-semibold text-slate-900">£{{ number_format($server->monthly_price_pence / 100, 2) }}</strong> /
                                    month</p>
                            @endif
                            <div class="flex items-center gap-2">
                                <button type="button" onclick="openConfirmModal('decline-order-{{ $server->id }}')"
                                    class="rounded-lg px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900">Decline</button>
                                <form method="POST" action="{{ route('admin.servers.approve', $server) }}">
                                    @csrf
                                    <x-button size="sm" icon="lucide:check">Approve and create</x-button>
                                </form>
                            </div>
                            <x-confirm-modal id="decline-order-{{ $server->id }}" title="Decline {{ $server->name }}?"
                                message="The order is cancelled. Nothing has been created at the provider." confirmLabel="Decline" method="DELETE"
                                :action="route('admin.servers.destroy', $server)" />
                        </li>
                    @endforeach
                </ul>
            </x-card>
        @endif

        @foreach ([['Shared pool', 'Lifna\'s own Pods. New sites on shared hosting go to whichever has the most room.', $shared, true], ['Dedicated servers', 'Customers\' own servers. Each runs only its owner\'s sites.', $dedicated, false]] as [$heading, $blurb, $list, $isShared])
            <x-card padding="p-0">
                <div class="flex items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">{{ $heading }} <span
                                class="ml-1 font-normal text-slate-400">{{ $list->count() }}</span></h2>
                        <p class="text-xs text-slate-500">{{ $blurb }}</p>
                    </div>
                </div>
                @if ($list->isEmpty())
                    <div class="p-6">
                        @if ($isShared)
                            <x-empty-state icon="lucide:server" title="No shared Pods yet"
                                description="Every site runs on this host for now. Add a Pod to give customers' sites somewhere to run.">
                                <x-slot:action>
                                    <x-button :href="route('admin.servers.create')" icon="lucide:plus" variant="secondary">Add a Pod</x-button>
                                </x-slot:action>
                            </x-empty-state>
                        @else
                            <p class="text-center text-sm text-slate-500">No customer has a dedicated server yet.</p>
                        @endif
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-100">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Pod</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">
                                        {{ $isShared ? 'Role' : 'Customer' }}</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Status</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Load</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Sites</th>
                                    <th class="px-5 py-2"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($list as $server)
                                    <tr class="align-top hover:bg-slate-50" data-server="{{ $server->slug }}"
                                        @if ($server->status === 'pending') data-pending @endif>
                                        <td class="px-5 py-3">
                                            <p class="text-sm font-semibold text-slate-900">{{ $server->name }}</p>
                                            <p class="text-xs text-slate-500">
                                                {{ $server->providerLabel() }}
                                                @if ($server->provider_server_type)
                                                    · {{ $server->provider_server_type }}
                                                @endif
                                                @if ($server->provider_location)
                                                    · {{ $server->provider_location }}
                                                @endif
                                            </p>
                                            @if ($server->public_ipv4)
                                                <p class="text-xs text-slate-400 font-mono">{{ $server->public_ipv4 }}</p>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 text-sm text-slate-700">
                                            {{ $isShared ? $server->roleLabel() : $server->agency?->name ?? $server->user?->name }}
                                        </td>
                                        <td class="px-5 py-3">
                                            <x-badge :tone="$server->statusTone()" :pulse="$server->status === 'pending'">{{ $server->statusLabel() }}</x-badge>
                                            <p class="mt-1 text-xs text-slate-500">
                                                {{ $server->last_heartbeat_at ? 'Seen ' . $server->last_heartbeat_at->diffForHumans() : 'Not seen yet' }}
                                            </p>
                                        </td>
                                        <td class="px-5 py-3 text-xs text-slate-600">
                                            @if ($server->capacity)
                                                <p>{{ $server->capacity['cpu_cores'] ?? '?' }} cores · load {{ $server->capacity['load_1m'] ?? '?' }}</p>
                                                <p>Memory {{ $server->usagePercent('memory') ?? '?' }}% · Disk {{ $server->usagePercent('disk') ?? '?' }}%</p>
                                            @else
                                                <span class="text-slate-400">—</span>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 text-sm font-mono text-slate-700">{{ $server->environments_count }}</td>
                                        <td class="px-5 py-3 text-right">
                                            <button type="button" onclick="openConfirmModal('remove-server-{{ $server->id }}')"
                                                class="text-xs font-medium text-red-700 hover:text-red-900">Remove</button>
                                            @php($removeMessage = $server->provider === 'manual' ? 'Its agent is disconnected from Lifna. The machine keeps running until you shut it down.' : 'The server is deleted at ' . $server->providerLabel() . ' along with everything on it.')
                                            <x-confirm-modal id="remove-server-{{ $server->id }}" title="Remove {{ $server->name }}?" :message="$removeMessage"
                                                confirmLabel="Remove" method="DELETE" :action="route('admin.servers.destroy', $server)" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        @endforeach
    </div>

    <div class="mt-6 flex flex-col gap-3 rounded-xl border border-slate-200 bg-white px-5 py-4 sm:flex-row sm:items-center" data-ssh-key>
        <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-700"><iconify-icon class="text-lg"
                icon="lucide:key-round"></iconify-icon></span>
        <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold text-slate-900">Lifna's SSH key</p>
            <p class="text-xs text-slate-500">Added to every server Lifna creates, for getting in if the agent can't. <span
                    class="font-mono">{{ $sshKey->fingerprint_sha256 }}</span></p>
        </div>
        <x-button :href="route('admin.servers.ssh-key')" variant="secondary" size="sm" icon="lucide:download">Download private key</x-button>
    </div>

    <script>
        // Creating and joining take a few minutes; refresh while a Pod is on its way, but never
        // while a one-time install command is on screen.
        if (document.querySelector('[data-pending]') && !document.querySelector('[data-install-command]')) {
            setTimeout(() => window.location.reload(), 15000);
        }
    </script>
</x-app-layout>
