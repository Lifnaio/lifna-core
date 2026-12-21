<x-app-layout title="Servers">
    <x-page-header title="Servers"
        subtitle="Servers that run your sites, previews included. Sites on a Lifna-managed server are looked after by Lifna and are not listed here.">
        @if ($podsEnabled)
            <x-slot:actions>
                <x-button :href="route('servers.create')" variant="secondary" icon="lucide:plus">Add a server</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if (!$podsEnabled)
        <x-alert tone="info" title="Coming soon" class="mb-4">Adding your own servers is not open yet. Your sites run on servers Lifna manages.</x-alert>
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

        @if ($servers->isEmpty())
            <x-lifna::empty-state :level="2" icon="lucide:server" title="No servers yet"
                description="Your sites run on a Lifna-managed server. Add a server of your own to run several sites on one machine you control.">
                <x-slot:action>
                    <x-lifna::button :href="route('servers.create')" icon="lucide:plus" variant="secondary">Add a server</x-lifna::button>
                </x-slot:action>
            </x-lifna::empty-state>
        @else
            <x-lifna::table caption="Your servers">
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Server</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Sites</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">CPU</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Memory</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Disk</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Cost</th>
                        <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($servers as $server)
                        @php
                            $ordered = $server->isAwaitingApproval();
                            $siteCount = (int) ($siteCounts[$server->id] ?? 0);
                            $where = $server->provider === 'manual' ? ($server->agency_id ? 'Agency server' : 'Connected by you') : $server->providerLabel();
                            $spec = implode(' · ', array_filter([$where, $server->provider_location, $server->provider_server_type]));
                            $sitesLabel =
                                $siteCount .
                                ' ' .
                                str('site')->plural($siteCount) .
                                ' · ' .
                                $server->environments_count .
                                ' ' .
                                str('environment')->plural($server->environments_count);
                            $seen = $ordered
                                ? 'Lifna is confirming your order'
                                : ($server->last_heartbeat_at
                                    ? 'Seen ' . $server->last_heartbeat_at->diffForHumans()
                                    : 'Not seen yet');
                            $cpu = $latestCpu[$server->id] ?? null;
                            $memory = $server->usagePercent('memory');
                            $disk = $server->usagePercent('disk');
                            $verb = $ordered ? 'Cancel order' : ($server->provider === 'manual' ? 'Disconnect' : 'Delete');
                            $confirmMessage = $ordered
                                ? 'Nothing has been created yet, so there is nothing to pay.'
                                : ($server->provider === 'manual'
                                    ? 'Lifna stops sending it work. The machine keeps running until you shut it down.'
                                    : 'The server and everything on it are deleted, and its billing stops.');
                            $canResize = !$ordered && in_array($server->provider, ['hetzner', 'digitalocean'], true) && $server->provider_server_id;
                        @endphp
                        <tr class="max-sm:relative" data-server="{{ $server->slug }}" @if (($server->status === 'pending' && !$ordered) || $server->isResizing()) data-pending @endif>
                            <td data-primary class="px-4 py-3 max-sm:!pr-10">
                                <a href="{{ route('servers.show', $server) }}"
                                    class="font-mono text-xs font-medium text-fg hover:underline hover:underline-offset-4">{{ $server->name }}</a>
                                <span class="mt-0.5 flex items-center gap-1.5 text-xs text-fg-muted" data-server-provider="{{ $server->provider }}">
                                    @if ($server->provider !== 'manual')
                                        <x-lifna::brand-logo :brand="$server->provider" size="xs" />
                                    @endif
                                    {{ $spec }}
                                </span>
                                @if ($server->isResizing())
                                    <span class="block text-xs text-fg-muted">Moving to <span class="font-mono">{{ $server->resizing_to }}</span></span>
                                @elseif ($server->autoscale_enabled)
                                    <span class="block text-xs text-fg-muted">Auto resize on</span>
                                @endif
                            </td>
                            <td data-label="Status" class="px-4 py-3">
                                @if ($server->reboot_required && !$ordered && $server->status === 'active')
                                    <x-lifna::badge tone="warning">Restart needed</x-lifna::badge>
                                @else
                                    <x-lifna::badge :tone="$ordered ? 'info' : $server->statusTone()">{{ $ordered ? 'Order received' : $server->statusLabel() }}</x-lifna::badge>
                                @endif
                                <span class="mt-1 block text-xs text-fg-muted">{{ $seen }}</span>
                            </td>
                            <td data-label="Sites" class="px-4 py-3">{{ $sitesLabel }}</td>
                            <td data-label="CPU" class="px-4 py-3"><span class="font-mono text-xs">{{ $cpu === null ? '–' : $cpu . '%' }}</span></td>
                            <td data-label="Memory" class="px-4 py-3"><span class="font-mono text-xs">{{ $memory === null ? '–' : $memory . '%' }}</span></td>
                            <td data-label="Disk" class="px-4 py-3"><span class="font-mono text-xs">{{ $disk === null ? '–' : $disk . '%' }}</span></td>
                            <td data-label="Cost" class="px-4 py-3 text-fg-muted">
                                {{ $server->monthly_price_pence ? '£' . number_format($server->monthly_price_pence / 100, 2) . ' / month' : '–' }}</td>
                            <td data-actions class="px-4 py-3 max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto sm:text-right">
                                <x-lifna::dropdown :id="'server-menu-' . $server->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $server->name" align="right" size="sm" variant="ghost">
                                    <x-lifna::dropdown-item icon="lucide:server" :href="route('servers.show', $server)">Open</x-lifna::dropdown-item>
                                    @if ($canResize)
                                        <x-lifna::dropdown-item icon="lucide:scaling" :href="route('servers.size', $server)">Resize</x-lifna::dropdown-item>
                                    @endif
                                    <x-lifna::dropdown-separator />
                                    <x-lifna::dropdown-item icon="lucide:trash-2" :danger="true"
                                        onclick="openConfirmModal('disconnect-server-{{ $server->id }}')">{{ $verb . '…' }}</x-lifna::dropdown-item>
                                </x-lifna::dropdown>
                                <x-confirm-modal id="disconnect-server-{{ $server->id }}" title="{{ $verb }}: {{ $server->name }}?"
                                    :message="$confirmMessage" :confirmLabel="$verb" method="DELETE" :action="route('servers.destroy', $server)" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif
        @if ($sharedSites > 0)
            <p class="mt-4 text-sm text-fg-muted" data-shared-sites>
                {{ $sharedSites . ' ' . str('site')->plural($sharedSites) . ($servers->isEmpty() ? ' run' : ' also run') . ' on a Lifna-managed server, looked after by Lifna.' }}
                <x-lifna::link :href="route('sites.index')">See all sites</x-lifna::link>
            </p>
        @endif

        <script>
            if (document.querySelector('[data-pending]') && !document.querySelector('[data-install-command]')) {
                window.lifnaWhenAwake(() => window.location.reload(), 15000);
            }
        </script>
    @endif
</x-app-layout>
