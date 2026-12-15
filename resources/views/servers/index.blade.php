<x-app-layout title="Your servers">
    <x-page-header title="Your servers" subtitle="Run your sites on a server you pay for directly. It only ever hosts your own sites, previews included."
        icon="lucide:server" />

    @if (!$podsEnabled)
        <x-alert tone="info" title="Coming soon" class="mb-4">Connecting your own server is not open yet. Your sites run on Lifna's shared servers.</x-alert>
    @else
        @if (session('install_command'))
            <x-card title="Install the Lifna agent" subtitle="Run this once as root on a fresh Ubuntu 22.04 or 24.04 server. The token in it works once."
                class="mb-4">
                <pre data-install-command class="overflow-x-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100 font-mono whitespace-pre-wrap break-all">{{ session('install_command') }}</pre>
                <p class="mt-3 text-xs text-slate-500">The agent installs Docker, opens only the web ports and connects out to Lifna. Lifna never logs in to
                    your server.</p>
            </x-card>
        @endif

        <div class="grid gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2">
                <x-card padding="p-0">
                    @if ($servers->isEmpty())
                        <div class="p-6">
                            <x-empty-state icon="lucide:server" title="No servers connected"
                                description="Your sites run on Lifna's shared servers. Connect your own to give them a machine of their own." />
                        </div>
                    @else
                        <table class="min-w-full divide-y divide-slate-100">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Server</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Role</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Status</th>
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
                                    @endphp
                                    <tr class="align-top" data-server="{{ $server->slug }}" @if ($server->status === 'pending') data-pending @endif>
                                        <td class="px-5 py-3">
                                            <p class="text-sm font-semibold text-slate-900">{{ $server->name }}</p>
                                            <p class="text-xs text-slate-500">{{ $server->agency_id ? 'Agency server' : 'Your server' }}</p>
                                        </td>
                                        <td class="px-5 py-3 text-sm text-slate-700">{{ $server->roleLabel() }}</td>
                                        <td class="px-5 py-3">
                                            <x-badge :tone="$tone"
                                                :pulse="$server->status === 'pending'">{{ $server->status === 'pending' ? 'Waiting for install' : ucfirst($server->status) }}</x-badge>
                                            <p class="mt-1 text-xs text-slate-500">
                                                {{ $server->last_heartbeat_at ? 'Seen ' . $server->last_heartbeat_at->diffForHumans() : 'Not seen yet' }}
                                                @if ($server->capacity)
                                                    · Memory {{ $server->usagePercent('memory') ?? '?' }}% · Disk {{ $server->usagePercent('disk') ?? '?' }}%
                                                @endif
                                            </p>
                                        </td>
                                        <td class="px-5 py-3 text-sm font-mono text-slate-700">{{ $server->environments_count }}</td>
                                        <td class="px-5 py-3 text-right">
                                            <button type="button" onclick="openConfirmModal('disconnect-server-{{ $server->id }}')"
                                                class="text-xs font-medium text-red-700 hover:text-red-900">Disconnect</button>
                                            <x-confirm-modal id="disconnect-server-{{ $server->id }}" title="Disconnect {{ $server->name }}?"
                                                message="Lifna stops sending it work. The machine keeps running until you shut it down."
                                                confirmLabel="Disconnect" method="DELETE" :action="route('servers.destroy', $server)" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-card>
            </div>

            <div>
                <x-card title="Connect a server">
                    <form method="POST" action="{{ route('servers.store') }}" class="space-y-4">
                        @csrf
                        <div>
                            <x-label for="name">Name</x-label>
                            <x-input id="name" name="name" :value="old('name')" placeholder="My Hetzner box" required maxlength="60" class="w-full" />
                        </div>
                        <div>
                            <x-label for="pool">Use it for</x-label>
                            <select id="pool" name="pool" class="w-full rounded-lg border-slate-200 text-sm">
                                @foreach (\App\Models\Server::ROLES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('pool', 'shared') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($agency)
                            <div>
                                <x-label for="owner">Belongs to</x-label>
                                <select id="owner" name="owner" class="w-full rounded-lg border-slate-200 text-sm">
                                    <option value="me" @selected(old('owner') === 'me')>Me</option>
                                    <option value="agency" @selected(old('owner', 'agency') === 'agency')>{{ $agency->name }} (all agency sites)</option>
                                </select>
                            </div>
                        @else
                            <input type="hidden" name="owner" value="me">
                        @endif
                        <p class="text-xs text-slate-500">You need a fresh Ubuntu 22.04 or 24.04 server with root access, from any provider. You pay the
                            provider directly.</p>
                        <x-button icon="lucide:plug" class="w-full">Get install command</x-button>
                    </form>
                </x-card>
            </div>
        </div>

        <script>
            if (document.querySelector('[data-pending]') && !document.querySelector('[data-install-command]')) {
                setTimeout(() => window.location.reload(), 15000);
            }
        </script>
    @endif
</x-app-layout>
