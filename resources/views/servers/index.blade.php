<x-app-layout title="Servers">
    <x-page-header title="Servers" :subtitle="$allowance
        ? 'Servers that run your websites, previews included. Several websites can share one.'
        : 'Servers that run your sites, previews included. Sites on one of Lifna’s own servers are not listed here.'">
        @if ($podsEnabled && $canManage)
            <x-slot:actions>
                <x-button :href="route('servers.create')" variant="secondary" icon="lucide:plus">Add a server</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if (!$podsEnabled)
        <x-alert tone="info" title="Coming soon" class="mb-4">Adding servers is not open yet. Your sites run on Lifna’s own servers.</x-alert>
    @else
        @if (session('return_to_site'))
            <x-lifna::alert tone="info" class="mb-4">
                <p>Once the server shows <strong class="font-medium">Online</strong>, pick it for your new site. What you filled in on the new-site form is
                    kept until you go back to it.</p>
                <x-button :href="route('sites.create')" variant="secondary" iconRight="lucide:arrow-right" class="mt-3">Back to new site</x-button>
            </x-lifna::alert>
        @endif

        @if (session('install_command'))
            <x-card title="Install the Lifna agent" subtitle="Run this once as root on a fresh Ubuntu 22.04 or 24.04 server. The token in it works once."
                class="mb-4">
                <x-lifna::log-viewer data-install-command :log="session('install_command')" source="Install command" :compact="true" />
                <p class="mt-3 text-xs text-fg-muted">The agent installs Docker, opens only the web ports and connects out to Lifna. Lifna never logs in to
                    your server.</p>
            </x-card>
        @endif

        @if ($allowance && $allowance['limit'])
            <p class="mb-4 text-sm text-fg-muted" data-server-allowance>
                {{ $allowance['used'] . ' of ' . $allowance['limit'] . ' ' . str('server')->plural($allowance['limit']) . ' in use on your plan.' }}
                @if ($allowance['used'] >= $allowance['limit'] && $canManage)
                    <x-lifna::link :href="route('workspace.subscription')">See plans</x-lifna::link>
                @endif
            </p>
        @endif

        @foreach ($movable as $server)
            <x-lifna::alert tone="neutral" class="mb-4" :title="$server->name . ' is in your personal space'" data-movable-server="{{ $server->slug }}">
                It only runs {{ $team->name }}’s sites. Move it here so the team’s plan covers it and everyone in the team can use it.
                <x-slot:actions>
                    <form method="POST" action="{{ route('servers.team', $server) }}"><x-lifna::button size="sm" variant="secondary">Move to
                            {{ $team->name }}</x-lifna::button>@csrf</form>
                </x-slot:actions>
            </x-lifna::alert>
        @endforeach

        @if ($servers->isEmpty())
            <x-lifna::empty-state :level="2" icon="lucide:server" title="No servers yet"
                description="Your sites run on servers. Add one and put as many sites on it as it has room for.">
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
                            $canResize =
                                $canManage && !$ordered && in_array($server->provider, ['hetzner', 'digitalocean'], true) && $server->provider_server_id;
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
                                <x-server-state :server="$server" />
                                <span class="mt-1 block text-xs text-fg-muted">{{ $seen }}</span>
                            </td>
                            <td data-label="Sites" class="px-4 py-3">{{ $sitesLabel }}</td>
                            <td data-label="CPU" class="px-4 py-3"><span class="font-mono text-xs">{{ $cpu === null ? '–' : $cpu . '%' }}</span></td>
                            <td data-label="Memory" class="px-4 py-3"><span class="font-mono text-xs">{{ $memory === null ? '–' : $memory . '%' }}</span></td>
                            <td data-label="Disk" class="px-4 py-3"><span class="font-mono text-xs">{{ $disk === null ? '–' : $disk . '%' }}</span></td>
                            <td data-label="Cost" class="px-4 py-3 text-fg-muted">
                                {{ $prices[$server->id] ?? null ? '£' . number_format($prices[$server->id] / 100, 2) . ' / month' : ($server->provider === 'manual' ? 'Billed by your provider' : '–') }}
                            </td>
                            <td data-actions class="px-4 py-3 max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto sm:text-right">
                                <x-lifna::dropdown :id="'server-menu-' . $server->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $server->name" align="right" size="sm" variant="ghost">
                                    <x-lifna::dropdown-item icon="lucide:server" :href="route('servers.show', $server)">Open</x-lifna::dropdown-item>
                                    @if ($canResize)
                                        <x-lifna::dropdown-item icon="lucide:scaling" :href="route('servers.size', $server)">Resize</x-lifna::dropdown-item>
                                    @endif
                                    @if (!$ordered && in_array($server->id, $canGive, true))
                                        <x-lifna::dropdown-item icon="lucide:arrow-right-left" :href="route('servers.transfer', $server)">Move to a new owner</x-lifna::dropdown-item>
                                    @endif
                                    @if ($canManage)
                                        <x-lifna::dropdown-separator />
                                        <x-lifna::dropdown-item icon="lucide:trash-2" :danger="true"
                                            onclick="openConfirmModal('disconnect-server-{{ $server->id }}')">{{ $verb . '…' }}</x-lifna::dropdown-item>
                                    @endif
                                </x-lifna::dropdown>
                                <x-confirm-modal id="disconnect-server-{{ $server->id }}" title="{{ $verb }}: {{ $server->name }}?"
                                    :message="$confirmMessage" :confirmLabel="$verb" method="DELETE" :action="route('servers.destroy', $server)">
                                    @if ($server->isDeletedWithProvider())
                                        <x-slot:form>
                                            <x-confirm-name :id="'delete-server-name-' . $server->id" what="server name" :name="$server->name" />
                                        </x-slot:form>
                                    @endif
                                </x-confirm-modal>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>
        @endif
        @if ($sharedSites > 0)
            <p class="mt-4 text-sm text-fg-muted" data-shared-sites>
                {{ $sharedSites . ' ' . str('site')->plural($sharedSites) . ($servers->isEmpty() ? ' ' : ' also ') . ($sharedSites === 1 ? 'runs' : 'run') . ' on Lifna’s own servers.' }}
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
