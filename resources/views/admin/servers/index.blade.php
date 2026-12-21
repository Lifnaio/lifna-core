<x-app-layout title="Servers (Admin)">
    <x-page-header title="Servers" subtitle="The shared pool that hosts customers' sites, and the dedicated servers customers run on.">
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

    @include('admin.servers._setup_problems')

    @if (session('install_command'))
        <x-card title="Connect your server" subtitle="Run this once as root on an Ubuntu 22.04 or 24.04 server. The token in it works once." class="mb-4">
            <pre data-install-command class="overflow-x-auto rounded-lg bg-slate-900 p-4 text-xs text-slate-100 font-mono whitespace-pre-wrap break-all">{{ session('install_command') }}</pre>
        </x-card>
    @endif

    <div class="space-y-6">
        @if ($orders->isNotEmpty())
            <x-card tone="accent" padding="p-0">
                <div class="flex items-center gap-3 border-b border-line px-5 py-4">
                    <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-accent-soft text-accent-fg"><iconify-icon class="text-lg"
                            icon="lucide:shopping-bag"></iconify-icon></span>
                    <div>
                        <h2 class="text-sm font-semibold text-fg">Dedicated server orders</h2>
                        <p class="text-xs text-fg-muted">Approving creates the server at the provider on Lifna's account. It joins Lifna by itself.</p>
                    </div>
                </div>
                <ul class="divide-y divide-line">
                    @foreach ($orders as $server)
                        <li class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center" data-order="{{ $server->slug }}">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-semibold text-fg">{{ $server->name }}
                                    <span class="font-normal text-fg-muted">for {{ $server->agency?->name ?? $server->user?->name }}</span>
                                </p>
                                <p class="text-xs text-fg-muted">
                                    {{ $server->providerLabel() }} · <span class="font-mono">{{ $server->provider_server_type }}</span> ·
                                    {{ $server->provider_location }} · ordered {{ $server->ordered_at?->diffForHumans() }}
                                </p>
                            </div>
                            @if ($server->monthly_price_pence)
                                <p class="text-sm text-fg-muted"><strong
                                        class="font-semibold text-fg">£{{ number_format($server->monthly_price_pence / 100, 2) }}</strong> /
                                    month</p>
                            @endif
                            <div class="flex items-center gap-2">
                                <button type="button" onclick="openConfirmModal('decline-order-{{ $server->id }}')"
                                    class="rounded-lg px-3 py-1.5 text-xs font-medium text-fg-muted hover:bg-subtle hover:text-fg">Decline</button>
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

        @foreach ([['Shared pool', 'Lifna\'s own Pods. Each new environment goes to a Pod whose role is made for its type (production, or previews and staging) before an any-environment Pod, then to the one with the fewest environments, then the one using the least memory.', $shared, true], ['Dedicated servers', 'Customers\' own servers. Each runs only its owner\'s sites.', $dedicated, false]] as [$heading, $blurb, $list, $isShared])
            <x-card padding="p-0">
                <div class="flex items-center justify-between gap-3 border-b border-line px-5 py-4">
                    <div>
                        <h2 class="text-sm font-semibold text-fg">{{ $heading }} <span
                                class="ml-1 font-normal text-fg-subtle">{{ $list->count() }}</span></h2>
                        <p class="text-xs text-fg-muted">{{ $blurb }}</p>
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
                            <p class="text-center text-sm text-fg-muted">No customer has a dedicated server yet.</p>
                        @endif
                    </div>
                @else
                    <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="{{ $heading }}">
                        <table class="min-w-full divide-y divide-line">
                            <thead class="bg-subtle">
                                <tr>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Pod</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">
                                        {{ $isShared ? 'Role' : 'Customer' }}</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Status</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Load</th>
                                    <th class="px-5 py-2 text-left text-xs font-semibold text-fg-muted uppercase tracking-wider">Sites</th>
                                    <th class="px-5 py-2"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                @foreach ($list as $server)
                                    <tr id="server-{{ $server->slug }}" class="scroll-mt-24 align-top hover:bg-subtle target:bg-accent-soft"
                                        data-server="{{ $server->slug }}" @if ($server->status === 'pending') data-pending @endif>
                                        <td class="px-5 py-3">
                                            <p class="text-sm font-semibold text-fg">{{ $server->name }}</p>
                                            <p class="text-xs text-fg-muted">
                                                {{ $server->providerLabel() }}
                                                @if ($server->provider_server_type)
                                                    · {{ $server->provider_server_type }}
                                                @endif
                                                @if ($server->provider_location)
                                                    · {{ $server->provider_location }}
                                                @endif
                                            </p>
                                            @if ($server->public_ipv4)
                                                <p class="text-xs text-fg-subtle font-mono">{{ $server->public_ipv4 }}</p>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 text-sm text-fg-muted">
                                            {{ $isShared ? $server->roleLabel() : $server->agency?->name ?? $server->user?->name }}
                                        </td>
                                        <td class="px-5 py-3">
                                            <x-badge :tone="$server->statusTone()" :pulse="$server->status === 'pending'">{{ $server->statusLabel() }}</x-badge>
                                            <p class="mt-1 text-xs text-fg-muted">
                                                {{ $server->last_heartbeat_at ? 'Seen ' . $server->last_heartbeat_at->diffForHumans() : 'Not seen yet' }}
                                            </p>
                                            @if ($server->pod_version)
                                                @php($lastUpgrade = $server->agent_upgrade)
                                                <p class="mt-1 text-xs text-fg-muted" data-agent-version>
                                                    Agent {{ str_starts_with($server->pod_version, 'v') ? '' : 'v' }}{{ $server->pod_version }}
                                                    @if ($progress->has($server->id))
                                                    @elseif ($needsReenrol->has($server->id))
                                                        <span class="text-warning-fg" title="Agents before v0.3.0 can't upgrade themselves">·
                                                            {{ $sshReenrol->canRun($server) ? 'Update agent' : 'Re-enrol' }} once to
                                                            update to {{ $agentTarget }}</span>
                                                    @endif
                                                </p>
                                                @if (is_array($lastUpgrade) &&
                                                        in_array($lastUpgrade['status'] ?? '', ['failed', 'rolled_back'], true) &&
                                                        $agentTarget === ($lastUpgrade['version'] ?? null) &&
                                                        !$upgrading->has($server->id) &&
                                                        !$progress->has($server->id))
                                                    <p class="mt-1 max-w-xs text-xs text-danger-fg" title="{{ $lastUpgrade['error'] ?? '' }}"
                                                        data-agent-upgrade-failed>
                                                        {{ ($lastUpgrade['via'] ?? null) === 'ssh' ? 'Re-enrol over SSH to' : 'Upgrade to' }}
                                                        {{ $lastUpgrade['version'] }}
                                                        {{ $lastUpgrade['status'] === 'rolled_back' ? 'rolled back' : 'failed' }}
                                                    </p>
                                                @endif
                                            @endif
                                            <div data-agent-progress="{{ $server->slug }}">
                                                @if ($progress->has($server->id))
                                                    @include('admin.servers._agent-progress', ['progress' => $progress->get($server->id)])
                                                @endif
                                            </div>
                                            @if ($upgradeFailures->has($server->id) && !$upgrading->has($server->id) && !$progress->has($server->id))
                                                <p class="mt-1 max-w-xs text-xs text-danger-fg" data-agent-upgrade-job-failed>
                                                    Upgrade to {{ $agentTarget }} failed:
                                                    {{ \Illuminate\Support\Str::limit($upgradeFailures->get($server->id), 160) }}
                                                </p>
                                            @endif
                                            @if ($server->reboot_required)
                                                <p class="mt-1 text-xs text-warning-fg" data-reboot-pending>
                                                    <iconify-icon icon="lucide:rotate-cw" class="align-[-2px]"></iconify-icon> Restarts at 04:00 for security
                                                    updates
                                                </p>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 text-xs text-fg-muted">
                                            @if ($server->capacity)
                                                <p>{{ $server->capacity['cpu_cores'] ?? '?' }} cores · load {{ $server->capacity['load_1m'] ?? '?' }}</p>
                                                @if ($server->usageSummary())
                                                    <p>{{ $server->usageSummary() }}</p>
                                                @endif
                                            @else
                                                <span class="text-fg-subtle">—</span>
                                            @endif
                                            @if ($server->last_heartbeat_at)
                                                <button type="button" data-usage-toggle="{{ $server->slug }}" aria-expanded="false"
                                                    aria-controls="usage-{{ $server->slug }}" data-usage-url="{{ route('admin.servers.usage', $server) }}"
                                                    class="mt-1.5 inline-flex items-center gap-1 font-medium text-accent-fg hover:text-accent-fg">
                                                    <iconify-icon icon="lucide:chart-line" aria-hidden="true"></iconify-icon><span data-usage-toggle-label>Show
                                                        graphs</span>
                                                </button>
                                            @endif
                                        </td>
                                        <td class="px-5 py-3 text-sm font-mono text-fg-muted">{{ $server->environments_count }}</td>
                                        <td class="px-5 py-3 text-right">
                                            @if (!$server->isLocal() && !$server->isRevoked())
                                                @php($joined = $server->last_heartbeat_at !== null)
                                                @if ($joined && $sshReenrol->canRun($server))
                                                    @if ($sshReenrol->running($server))
                                                        <p class="mb-2 text-xs text-accent-fg" data-reenrolling>{{ $sshReenrol->progress($server) }}</p>
                                                    @else
                                                        <form method="POST" action="{{ route('admin.servers.reenrol', $server) }}" class="mb-2"
                                                            data-reenrol>
                                                            @csrf
                                                            <button type="submit" class="text-xs font-medium text-accent-fg hover:text-accent-fg"
                                                                title="Lifna logs in with its own SSH key and reinstalls the agent at {{ $agentTarget ?? 'the configured release' }}. Sites keep serving.">{{ $needsReenrol->has($server->id) ? 'Update agent' : 'Re-enrol' }}</button>
                                                        </form>
                                                    @endif
                                                @endif
                                                <form method="POST" action="{{ route('admin.servers.join-command', $server) }}" class="mb-2"
                                                    data-join-command>
                                                    @csrf
                                                    <button type="submit"
                                                        class="text-xs font-medium {{ $joined && $sshReenrol->canRun($server) ? 'text-fg-muted hover:text-fg-muted' : 'text-accent-fg hover:text-accent-fg' }}"
                                                        title="{{ $joined ? 'A one-time command to run as root on the server yourself' : 'For when it has not checked in: run the command on the server yourself' }}">{{ $joined && $sshReenrol->canRun($server) ? 'Show command' : ($joined ? 'Re-enrol' : 'Get join command') }}</button>
                                                </form>
                                            @endif
                                            <button type="button" onclick="openConfirmModal('remove-server-{{ $server->id }}')"
                                                class="text-xs font-medium text-danger-fg hover:text-danger-fg">Remove</button>
                                            @php($removeMessage = $server->provider === 'manual' ? 'Its agent is disconnected from Lifna. The machine keeps running until you shut it down.' : 'The server is deleted at ' . $server->providerLabel() . ' along with everything on it.')
                                            <x-confirm-modal id="remove-server-{{ $server->id }}" title="Remove {{ $server->name }}?" :message="$removeMessage"
                                                confirmLabel="Remove" method="DELETE" :action="route('admin.servers.destroy', $server)" />
                                        </td>
                                    </tr>
                                    @if ($server->last_heartbeat_at)
                                        <tr id="usage-{{ $server->slug }}" data-usage-row="{{ $server->slug }}" hidden>
                                            <td colspan="6" class="bg-subtle px-5 py-4">
                                                <div data-usage-body>
                                                    <p class="py-10 text-center text-xs text-fg-subtle">Loading…</p>
                                                </div>
                                            </td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        @endforeach
    </div>

    <x-card title="Runner image rollout" :subtitle="$rollout['enabled']
        ? 'Sites move onto a newly published PHP runner every night at ' . $rollout['at'] . ', test environments first, stopping if a site fails to come back.'
        : 'The nightly rollout is off (LIFNA_RUNNER_AUTO_ROLLOUT=false). Sites only move onto a new PHP runner when you roll out.'" class="mt-6" data-runner-rollout>
        <x-slot:actions>
            <form method="POST" action="{{ route('admin.servers.runner-rollout') }}">
                @csrf
                <x-button size="sm" icon="lucide:rocket" :disabled="$rollout['running'] || $rollout['requested'] !== null">Roll out now</x-button>
            </form>
        </x-slot:actions>
        <div class="space-y-2 text-sm">
            <p class="text-fg-muted">For a critical PHP security fix: once the new runner images are published, roll out now instead of waiting for the night.
                Each site restarts briefly.</p>
            @if ($rollout['running'])
                <p class="flex items-center gap-2 text-fg-muted"><x-badge tone="purple" :pulse="true">Rolling out</x-badge> Sites are being moved one at
                    a time.</p>
            @elseif ($rollout['requested'])
                <p class="flex items-center gap-2 text-fg-muted"><x-badge tone="purple" :pulse="true">Starting</x-badge>
                    {{ $rollout['requested']['user'] }} asked for a rollout {{ $rollout['requested']['at']->diffForHumans() }}. It starts within a minute.</p>
            @endif
            @if ($rollout['last'])
                <details class="group">
                    <summary class="flex cursor-pointer items-center gap-2 text-fg-muted">
                        <x-badge :tone="$rollout['last']['ok'] ? 'success' : 'danger'">{{ $rollout['last']['ok'] ? 'Last rollout finished' : 'Last rollout stopped' }}</x-badge>
                        <span>{{ $rollout['last']['at']->diffForHumans() }}. {{ $rollout['last']['summary'] }}</span>
                    </summary>
                    <pre class="mt-2 max-h-64 overflow-auto rounded-lg bg-slate-900 p-3 font-mono text-xs text-slate-100 whitespace-pre-wrap">{{ $rollout['last']['details'] }}</pre>
                </details>
            @endif
        </div>
    </x-card>

    <x-card title="SSH access" subtitle="Every server Lifna creates accepts these keys, so you can log in as root if the agent can't help." class="mt-6"
        data-ssh-key>
        <ul class="-mx-6 divide-y divide-line border-y border-line">
            <li class="flex flex-col gap-3 px-6 py-3 sm:flex-row sm:items-center">
                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg"><iconify-icon class="text-lg"
                        icon="lucide:key-round"></iconify-icon></span>
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-fg">lifna-cloud <span class="font-normal text-fg-muted">· made by Lifna</span></p>
                    <p class="truncate font-mono text-xs text-fg-muted">{{ $sshKey->fingerprint_sha256 }}</p>
                </div>
                <x-button :href="route('admin.servers.ssh-key')" variant="secondary" size="sm" icon="lucide:download">Download private key</x-button>
            </li>
            @foreach ($operatorKeys as $key)
                <li class="flex flex-col gap-3 px-6 py-3 sm:flex-row sm:items-center" data-operator-key="{{ $key->name }}">
                    <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-subtle text-fg-muted"><iconify-icon class="text-lg"
                            icon="lucide:user-round"></iconify-icon></span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-semibold text-fg">{{ $key->name }} <span class="font-normal text-fg-muted">· added by
                                {{ $key->addedBy?->name ?? 'an admin' }} {{ $key->created_at?->diffForHumans() }}</span></p>
                        <p class="truncate font-mono text-xs text-fg-muted">MD5 {{ $key->fingerprint_md5 }}</p>
                    </div>
                    <form method="POST" action="{{ route('admin.servers.ssh-keys.destroy', $key) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="text-sm font-medium text-danger-fg hover:text-danger-fg">Remove</button>
                    </form>
                </li>
            @endforeach
        </ul>

        <form method="POST" action="{{ route('admin.servers.ssh-keys.store') }}" class="mt-4 grid gap-3 md:grid-cols-[200px,1fr,auto] md:items-start">
            @csrf
            <div>
                <x-label for="key_name">Name</x-label>
                <x-input id="key_name" name="key_name" :value="old('key_name')" placeholder="chris-macbook" maxlength="40" required class="w-full" />
                @error('key_name')
                    <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                @enderror
            </div>
            <div>
                <x-label for="public_key">Your public key</x-label>
                <textarea id="public_key" name="public_key" rows="2" required placeholder="ssh-ed25519 AAAA… you@laptop"
                    class="w-full rounded-lg border-line font-mono text-xs">{{ old('public_key') }}</textarea>
                <p class="mt-1 text-xs text-fg-muted">On a Mac: <span class="font-mono">cat ~/.ssh/id_ed25519.pub</span>. Applies to servers created from now
                    on.</p>
                @error('public_key')
                    <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                @enderror
            </div>
            <div class="md:pt-6">
                <x-button variant="primary" icon="lucide:plus">Add key</x-button>
            </div>
        </form>
    </x-card>

    @include('partials.line-chart-script')
    <script>
        // Creating and joining take a few minutes; refresh while a Pod is on its way, but never
        // while a one-time install command is on screen.
        if (document.querySelector('[data-pending]') && !document.querySelector('[data-install-command]')) {
            window.lifnaWhenAwake(() => window.location.reload(), 15000);
        }

        (function() {
            function elapsed(since) {
                const seconds = Math.max(0, Math.floor(Date.now() / 1000) - since);
                return seconds < 60 ? seconds + 's' : Math.floor(seconds / 60) + 'm ' + String(seconds % 60).padStart(2, '0') + 's';
            }

            setInterval(() => document.querySelectorAll('[data-since]').forEach((el) => {
                el.textContent = elapsed(Number(el.dataset.since));
            }), 1000);

            // Agent updates move through their steps in a minute or two; follow them without a reload,
            // and reload once one finishes so the new version and buttons show.
            async function pollProgress() {
                const slots = [...document.querySelectorAll('[data-agent-progress]')];
                if (!slots.some((slot) => slot.children.length) || document.querySelector('[data-install-command]')) return;
                try {
                    const response = await fetch(@json(route('admin.servers.progress')), {
                        headers: {
                            Accept: 'application/json'
                        }
                    });
                    if (!response.ok) return window.lifnaWhenAwake(pollProgress, 10000);
                    const {
                        servers
                    } = await response.json();
                    let finished = false;
                    slots.forEach((slot) => {
                        const html = servers[slot.dataset.agentProgress];
                        if (html) slot.innerHTML = html;
                        else if (slot.children.length) finished = true;
                    });
                    if (finished) return window.location.reload();
                } catch (e) {}
                window.lifnaWhenAwake(pollProgress, 5000);
            }
            window.lifnaWhenAwake(pollProgress, 5000);

            function drawCharts(body) {
                const {
                    colours,
                    lineChart
                } = window.lifnaCharts;
                const range = body.querySelector('[data-usage-range]')?.dataset.usageRange;
                const label = (s) => new Date(s.date).toLocaleString(undefined, range === '24h' ? {
                    hour: '2-digit',
                    minute: '2-digit'
                } : {
                    day: 'numeric',
                    month: 'short',
                    hour: '2-digit',
                    minute: '2-digit'
                });
                const percent = {
                    max: 100,
                    spanGaps: false,
                    label,
                    format: (v) => Math.round(v) + '%'
                };
                const charts = [
                    ['cpu', 'CPU', colours.purple],
                    ['memory', 'Memory', colours.blue],
                    ['disk', 'Disk', colours.fuchsia],
                ];
                window.lifnaCharts.ready(() => charts.forEach(([key, name, colour]) => {
                    const canvas = body.querySelector('canvas[id$="-' + key + '"]');
                    if (canvas) lineChart(canvas, [{
                        label: name,
                        colour,
                        value: (s) => s[key]
                    }], percent);
                }));
            }

            async function loadUsage(button, range) {
                const body = document.querySelector('[data-usage-row="' + button.dataset.usageToggle + '"] [data-usage-body]');
                const url = new URL(button.dataset.usageUrl, window.location.href);
                if (range) url.searchParams.set('range', range);
                body.style.minHeight = body.offsetHeight + 'px';
                try {
                    const response = await fetch(url, {
                        headers: {
                            Accept: 'text/html'
                        }
                    });
                    body.innerHTML = response.ok ? await response.text() :
                        '<p class="py-10 text-center text-xs text-danger-fg">Could not load the graphs. Try again in a moment.</p>';
                } catch (e) {
                    body.innerHTML = '<p class="py-10 text-center text-xs text-danger-fg">Could not load the graphs. Try again in a moment.</p>';
                }
                body.style.minHeight = '';
                body.querySelectorAll('[data-usage-range-button]').forEach((rangeButton) => {
                    rangeButton.addEventListener('click', () => loadUsage(button, rangeButton.dataset.usageRangeButton));
                });
                drawCharts(body);
            }

            document.querySelectorAll('[data-usage-toggle]').forEach((button) => {
                button.addEventListener('click', () => {
                    const row = document.querySelector('[data-usage-row="' + button.dataset.usageToggle + '"]');
                    const open = row.hidden;
                    row.hidden = !open;
                    button.setAttribute('aria-expanded', open ? 'true' : 'false');
                    button.querySelector('[data-usage-toggle-label]').textContent = open ? 'Hide graphs' : 'Show graphs';
                    if (open && !row.dataset.loaded) {
                        row.dataset.loaded = '1';
                        loadUsage(button);
                    }
                });
            });
        })();
    </script>
</x-app-layout>
