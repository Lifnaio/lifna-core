<x-app-layout title="Servers (Admin)">
    <x-page-header title="Servers" subtitle="Pods that host customer sites. Add one when you need more room, and give each a role." icon="lucide:server" />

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

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            <x-card padding="p-0">
                @if ($servers->isEmpty())
                    <div class="p-6">
                        <x-empty-state icon="lucide:server" title="No Pods yet"
                            description="Every site runs on this host for now. Add a Pod to start moving sites onto their own servers." />
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-100">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Pod</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Role</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Status</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Load</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Sites</th>
                                    <th class="px-5 py-2"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($servers as $server)
                                    @php
                                        $tone = match ($server->status) {
                                            'active' => 'success',
                                            'degraded' => 'warning',
                                            'offline' => 'danger',
                                            default => 'info',
                                        };
                                        $statusLabel =
                                            $server->status === 'pending'
                                                ? ($server->provider === 'manual'
                                                    ? 'Waiting for install'
                                                    : 'Creating')
                                                : ucfirst($server->status);
                                    @endphp
                                    <tr class="align-top hover:bg-slate-50" data-server="{{ $server->slug }}"
                                        @if ($server->status === 'pending') data-pending @endif>
                                        <td class="px-5 py-3">
                                            <p class="text-sm font-semibold text-slate-900">{{ $server->name }}</p>
                                            <p class="text-xs text-slate-500">
                                                {{ $server->provider === 'manual' ? 'Own server' : ucfirst($server->provider) }}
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
                                        <td class="px-5 py-3 text-sm text-slate-700">{{ $server->roleLabel() }}</td>
                                        <td class="px-5 py-3">
                                            <x-badge :tone="$tone" :pulse="$server->status === 'pending'">{{ $statusLabel }}</x-badge>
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
                                            <x-confirm-modal id="remove-server-{{ $server->id }}" title="Remove {{ $server->name }}?" :message="$server->provider === 'manual' ? 'Its agent is disconnected from Lifna. The machine keeps running until you shut it down.' : 'The server is deleted at ' . ucfirst($server->provider) . ' along with everything on it.'"
                                                confirmLabel="Remove" method="DELETE" :action="route('admin.servers.destroy', $server)" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        </div>

        <div>
            <x-card title="Add a Pod">
                <form method="POST" action="{{ route('admin.servers.store') }}" class="space-y-4" data-add-pod>
                    @csrf
                    <div>
                        <x-label for="name">Name</x-label>
                        <x-input id="name" name="name" :value="old('name')" placeholder="Production 1" required maxlength="60" class="w-full" />
                    </div>

                    <div>
                        <x-label for="pool">Role</x-label>
                        <select id="pool" name="pool" class="w-full rounded-lg border-slate-200 text-sm">
                            @foreach (\App\Models\Server::ROLES as $value => $label)
                                <option value="{{ $value }}" @selected(old('pool', 'production') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-500">New environments go to a Pod whose role matches them.</p>
                    </div>

                    <fieldset>
                        <legend class="block text-sm font-medium text-slate-700 mb-1">Where it runs</legend>
                        <div class="grid grid-cols-2 gap-2">
                            <label
                                class="flex items-center gap-2 rounded-lg border border-slate-200 p-2 text-sm has-[:checked]:border-purple-500 has-[:checked]:bg-purple-50">
                                <input type="radio" name="provider" value="hetzner" @checked(old('provider', $hetznerConfigured ? 'hetzner' : 'manual') === 'hetzner') @disabled(!$hetznerConfigured)>
                                Hetzner Cloud
                            </label>
                            <label
                                class="flex items-center gap-2 rounded-lg border border-slate-200 p-2 text-sm has-[:checked]:border-purple-500 has-[:checked]:bg-purple-50">
                                <input type="radio" name="provider" value="manual" @checked(old('provider', $hetznerConfigured ? 'hetzner' : 'manual') === 'manual')>
                                Your own server
                            </label>
                        </div>
                        @if (!$hetznerConfigured)
                            <p class="mt-1 text-xs text-slate-500">Set <code class="font-mono">LIFNA_HETZNER_API_TOKEN</code> to create Hetzner servers from
                                here.</p>
                        @endif
                    </fieldset>

                    @if ($catalogue)
                        <div data-hetzner-fields class="space-y-4">
                            <div>
                                <x-label for="location">Location</x-label>
                                <select id="location" name="location" class="w-full rounded-lg border-slate-200 text-sm">
                                    @foreach ($catalogue['locations'] as $location)
                                        <option value="{{ $location['name'] }}" @selected(old('location', $defaults['location']) === $location['name'])>{{ $location['city'] }}
                                            ({{ $location['name'] }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <x-label for="server_type">Size</x-label>
                                <select id="server_type" name="server_type" class="w-full rounded-lg border-slate-200 text-sm">
                                    @foreach ($catalogue['server_types'] as $type)
                                        @php
                                            $memory = rtrim(rtrim(number_format($type['memory_gb'], 1), '0'), '.');
                                            $typeLabel = strtoupper($type['name']) . " · {$type['cores']} vCPU · {$memory} GB · {$type['disk_gb']} GB disk";
                                            $typeLabel .= $type['architecture'] === 'arm' ? ' · Arm' : '';
                                        @endphp
                                        <option value="{{ $type['name'] }}" data-prices='@json($type['monthly_eur'])' @selected(old('server_type', $defaults['server_type']) === $type['name'])>
                                            {{ $typeLabel }}
                                        </option>
                                    @endforeach
                                </select>
                                <p data-price class="mt-1 text-xs text-slate-500"></p>
                            </div>
                        </div>
                    @elseif ($catalogueError)
                        <x-alert tone="danger" title="Hetzner is not reachable">{{ $catalogueError }}</x-alert>
                    @endif

                    <x-button icon="lucide:plus" :disabled="!$podsEnabled" class="w-full">Add Pod</x-button>
                </form>
            </x-card>
        </div>
    </div>

    <script>
        (() => {
            const form = document.querySelector('[data-add-pod]');
            const hetznerFields = form?.querySelector('[data-hetzner-fields]');
            const price = form?.querySelector('[data-price]');
            const sync = () => {
                const provider = form.querySelector('input[name="provider"]:checked')?.value;
                if (hetznerFields) {
                    hetznerFields.hidden = provider !== 'hetzner';
                    hetznerFields.querySelectorAll('select').forEach((el) => {
                        el.disabled = provider !== 'hetzner';
                    });
                }
                if (price) {
                    const option = form.querySelector('#server_type')?.selectedOptions[0];
                    const location = form.querySelector('#location')?.value;
                    const prices = option ? JSON.parse(option.dataset.prices || '{}') : {};
                    price.textContent = prices[location] ? `About €${prices[location]} a month at Hetzner, billed to the Hetzner account.` :
                        'Not offered in this location.';
                }
            };
            form?.addEventListener('change', sync);
            sync();

            // Creating and joining take a few minutes; refresh while a Pod is on its way, but never
            // while a one-time install command is on screen.
            if (document.querySelector('[data-pending]') && !document.querySelector('[data-install-command]')) {
                setTimeout(() => window.location.reload(), 15000);
            }
        })();
    </script>
</x-app-layout>
