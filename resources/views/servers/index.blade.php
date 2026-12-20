<x-app-layout title="Your servers">
    <x-page-header title="Your servers" subtitle="Dedicated servers that only ever run your own sites, previews included." icon="lucide:server">
        @if ($podsEnabled)
            <x-slot:actions>
                <x-button :href="route('servers.create')" icon="lucide:plus">Add a server</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if (!$podsEnabled)
        <x-alert tone="info" title="Coming soon" class="mb-4">Dedicated servers are not open yet. Your sites run on Lifna's shared servers.</x-alert>
    @else
        @if (session('return_to_site'))
            <div
                class="mb-4 flex flex-col gap-3 rounded-xl border border-accent-line bg-accent-soft/70 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-fg-muted">Once the server shows <strong class="font-semibold text-fg">Active</strong>, pick it for your
                    new site. What you filled in on the new-site form is kept until you go back to it.</p>
                <x-button :href="route('sites.create', ['hosting' => 'dedicated'])" variant="secondary" iconRight="lucide:arrow-right" class="whitespace-nowrap">Back to new site</x-button>
            </div>
        @endif

        @if (session('install_command'))
            <x-card title="Install the Lifna agent" subtitle="Run this once as root on a fresh Ubuntu 22.04 or 24.04 server. The token in it works once."
                class="mb-4">
                <pre data-install-command class="overflow-x-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100 font-mono whitespace-pre-wrap break-all">{{ session('install_command') }}</pre>
                <p class="mt-3 text-xs text-fg-muted">The agent installs Docker, opens only the web ports and connects out to Lifna. Lifna never logs in to
                    your server.</p>
            </x-card>
        @endif

        <x-card padding="p-0">
            @if ($servers->isEmpty())
                <div class="p-6">
                    <x-empty-state icon="lucide:server" title="No servers yet"
                        description="Your sites run on Lifna's shared servers. Add a dedicated server to give them a machine of their own.">
                        <x-slot:action>
                            <x-button :href="route('servers.create')" icon="lucide:plus" variant="secondary">Add a server</x-button>
                        </x-slot:action>
                    </x-empty-state>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-line">
                        <thead class="bg-subtle">
                            <tr>
                                <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Server</th>
                                <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Size</th>
                                <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Status</th>
                                <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Sites</th>
                                <th class="px-5 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            @foreach ($servers as $server)
                                @php($ordered = $server->isAwaitingApproval())
                                <tr class="align-top" data-server="{{ $server->slug }}" @if (($server->status === 'pending' && !$ordered) || $server->isResizing()) data-pending @endif>
                                    <td class="px-5 py-3">
                                        <a href="{{ route('servers.show', $server) }}"
                                            class="text-sm font-semibold text-fg hover:underline">{{ $server->name }}</a>
                                        <p class="text-xs text-fg-muted">
                                            {{ $server->provider === 'manual' ? ($server->agency_id ? 'Agency server' : 'Connected by you') : 'Run by Lifna on ' . $server->providerLabel() }}
                                            @if ($server->provider_location)
                                                · {{ $server->provider_location }}
                                            @endif
                                        </p>
                                    </td>
                                    <td class="px-5 py-3 text-sm text-fg-muted">
                                        @if ($server->provider_server_type)
                                            <span class="font-mono">{{ $server->provider_server_type }}</span>
                                        @else
                                            <span class="text-fg-subtle">—</span>
                                        @endif
                                        @if ($server->monthly_price_pence)
                                            <p class="text-xs text-fg-muted">£{{ number_format($server->monthly_price_pence / 100, 2) }} / month</p>
                                        @endif
                                        @if ($server->isResizing())
                                            <p class="text-xs text-fg-muted">Moving to <span class="font-mono">{{ $server->resizing_to }}</span></p>
                                        @elseif ($server->autoscale_enabled)
                                            <p class="text-xs text-fg-muted">Auto resize on</p>
                                        @endif
                                    </td>
                                    <td class="px-5 py-3">
                                        <x-badge :tone="$ordered ? 'purple' : $server->statusTone()" :pulse="$server->status === 'pending' && !$ordered">{{ $ordered ? 'Order received' : $server->statusLabel() }}</x-badge>
                                        <p class="mt-1 text-xs text-fg-muted">
                                            @if ($ordered)
                                                Lifna is confirming your order
                                            @else
                                                {{ $server->last_heartbeat_at ? 'Seen ' . $server->last_heartbeat_at->diffForHumans() : 'Not seen yet' }}
                                                @if ($server->usageSummary())
                                                    · {{ $server->usageSummary() }}
                                                @endif
                                            @endif
                                        </p>
                                    </td>
                                    <td class="px-5 py-3 text-sm font-mono text-fg-muted">{{ $server->environments_count }}</td>
                                    <td class="px-5 py-3 text-right whitespace-nowrap">
                                        @if (!$ordered && in_array($server->provider, ['hetzner', 'digitalocean'], true) && $server->provider_server_id)
                                            <a href="{{ route('servers.size', $server) }}"
                                                class="mr-3 text-xs font-medium text-accent-fg hover:text-accent-fg">Resize</a>
                                        @endif
                                        @php($verb = $ordered ? 'Cancel order' : ($server->provider === 'manual' ? 'Disconnect' : 'Delete'))
                                        <button type="button" onclick="openConfirmModal('disconnect-server-{{ $server->id }}')"
                                            class="text-xs font-medium text-danger-fg hover:text-danger-fg">{{ $verb }}</button>
                                        @php($confirmMessage = $ordered ? 'Nothing has been created yet, so there is nothing to pay.' : ($server->provider === 'manual' ? 'Lifna stops sending it work. The machine keeps running until you shut it down.' : 'The server and everything on it are deleted, and its billing stops.'))
                                        <x-confirm-modal id="disconnect-server-{{ $server->id }}" title="{{ $verb }}: {{ $server->name }}?"
                                            :message="$confirmMessage" :confirmLabel="$verb" method="DELETE" :action="route('servers.destroy', $server)" />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>

        <script>
            if (document.querySelector('[data-pending]') && !document.querySelector('[data-install-command]')) {
                setTimeout(() => window.location.reload(), 15000);
            }
        </script>
    @endif
</x-app-layout>
