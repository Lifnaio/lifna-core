@php
    $ordered = $server->isAwaitingApproval();
    $typeLabels = ['production' => 'Production', 'development' => 'Test', 'preview' => 'Preview'];
    $where = $server->provider === 'manual' ? ($server->agency_id ? 'Agency server' : 'Connected by you') : $server->providerLabel();
    $placeLabel = implode(' · ', array_filter([$where, $server->provider_location]));
    $gb = fn($bytes) => is_numeric($bytes) ? (int) round((float) $bytes / 1024 ** 3) . ' GB' : null;
    $cores = $server->capacity['cpu_cores'] ?? null;
    $specLabel = implode(
        ' · ',
        array_filter([
            $server->provider_server_type,
            is_numeric($cores) ? (int) $cores . ' vCPU' : null,
            $gb($server->capacity['memory_bytes'] ?? null),
            $gb($server->capacity['disk_bytes'] ?? null),
        ]),
    );
    $costLabel = $server->monthly_price_pence ? '£' . number_format($server->monthly_price_pence / 100, 2) . ' / month' : null;

    $allEnvironments = $sites->flatten(1);
    $running = $allEnvironments->where('status', 'active')->count();
    $failing = $allEnvironments->where('status', 'failed')->count();
    $siteCount = $sites->count();

    $serverItem = [
        'name' => 'Server',
        'icon' => 'lucide:server',
        'status' => $ordered
            ? 'pending'
            : match ($server->statusTone()) {
                'success' => 'success',
                'warning' => 'warning',
                'danger' => 'danger',
                default => 'pending',
            },
        'state' => $ordered ? 'Order received' : $server->statusLabel(),
        'detail' => $ordered
            ? 'Lifna is confirming your order'
            : ($server->last_heartbeat_at
                ? 'seen ' . $server->last_heartbeat_at->diffForHumans()
                : 'not seen yet'),
    ];
    $sitesItem = [
        'name' => 'Sites',
        'icon' => 'lucide:globe',
        'status' => $failing > 0 ? 'danger' : ($siteCount === 0 ? 'neutral' : 'success'),
        // Sites and environments are counted separately: one site usually has several environments on the server.
        'state' => $siteCount === 0 ? 'None yet' : $siteCount . ' ' . str('site')->plural($siteCount),
        'detail' => $allEnvironments->isEmpty()
            ? null
            : ($failing > 0
                ? $failing . ' of ' . $allEnvironments->count() . ' ' . str('environment')->plural($allEnvironments->count()) . ' failed'
                : $running . ' of ' . $allEnvironments->count() . ' ' . str('environment')->plural($allEnvironments->count()) . ' running'),
    ];
    if ($failing > 0) {
        $sitesItem['note'] = 'An environment on this server failed to start. Open it below to see why.';
    }
    $capacityItem = ['name' => 'Capacity', 'icon' => 'lucide:gauge'];
    if ($usage === null && $meters === []) {
        $capacityItem += ['status' => 'unknown', 'state' => 'Not reported yet'];
    } elseif ($pressure !== null) {
        $capacityItem += ['status' => 'warning', 'state' => 'Getting full', 'note' => ucfirst($pressure) . '.'];
        if ($server->canResize()) {
            $capacityItem['href'] = route('servers.size', $server);
        }
    } else {
        $capacityItem += ['status' => 'success', 'state' => 'Fits its size', 'detail' => 'last 24 hours'];
    }
    $updatesItem = $server->needsRestart()
        ? [
            'name' => 'Updates',
            'icon' => 'lucide:refresh-cw',
            'status' => 'warning',
            'state' => 'Restart needed',
            'note' => 'Updates on this server only take effect after a restart. Sites stay online until then.',
        ]
        : ['name' => 'Updates', 'icon' => 'lucide:refresh-cw', 'status' => 'success', 'state' => 'No restart needed'];
    $backupsItem = null;
    if ($backups !== null) {
        $providerName = $server->providerLabel();
        $backupsItem =
            ['name' => 'Server backups', 'icon' => 'lucide:archive'] +
            match ($backups['state']) {
                'ok' => ['status' => 'success', 'state' => 'Up to date', 'detail' => 'last ' . $backups['latest']->diffForHumans()],
                'waiting' => ['status' => 'pending', 'state' => 'First one due', 'detail' => 'daily at ' . $providerName],
                'overdue' => [
                    'status' => 'warning',
                    'state' => 'Overdue',
                    'detail' => 'last ' . $backups['latest']->diffForHumans(),
                    'note' => $providerName . ' has not finished a backup of this server since ' . $backups['latest']->format('j M Y') . '.',
                ],
                'off' => [
                    'status' => 'warning',
                    'state' => 'Off',
                    'note' =>
                        $providerName . '’s daily backups of the whole server are turned off. The backups on each site’s Backups page are separate from these.',
                ],
                'unknown' => ['status' => 'unknown', 'state' => 'Not available', 'detail' => 'couldn’t reach ' . $providerName],
            };
    }
    $healthItems = array_values(array_filter([$serverItem, $sitesItem, $capacityItem, $backupsItem, $updatesItem]));

    $backupStats = [];
    if ($backups !== null && $backups['latest'] !== null) {
        $backupStats = [
            ['label' => 'Last backup', 'value' => $backups['latest']->utc()->format('j M, H:i') . ' UTC', 'hint' => $backups['latest']->diffForHumans()],
            ['label' => 'Kept', 'value' => (string) $backups['kept'], 'hint' => 'copies of the whole server'],
            ['label' => 'Size', 'value' => number_format($backups['size_gb'], 1) . ' GB', 'hint' => 'of the last backup'],
        ];
        if ($backups['window'] !== null) {
            $backupStats[] = ['label' => 'Runs daily', 'value' => $backups['window'], 'hint' => 'at ' . $server->providerLabel()];
        }
    }

    $capacityStats = [];
    if ($usage !== null) {
        $capacityStats[] = [
            'label' => 'CPU, average',
            'value' => $usage['cpu_avg'] . '%',
            'hint' => 'peak ' . $usage['cpu_p95'] . '%' . (is_numeric($cores) ? ' on ' . (int) $cores . ' cores' : ''),
        ];
        $capacityStats[] = ['label' => 'Memory, average', 'value' => $usage['memory_avg'] . '%', 'hint' => 'peak ' . $usage['memory_p95'] . '%'];
    }
    if (isset($meters['Memory']) && $usage === null) {
        $capacityStats[] = ['label' => 'Memory', 'value' => $meters['Memory'] . '%', 'hint' => 'at the last check'];
    }
    if (isset($meters['Disk'])) {
        $diskUsed = $gb($server->capacity['disk_used_bytes'] ?? null);
        $diskTotal = $gb($server->capacity['disk_bytes'] ?? null);
        $capacityStats[] = [
            'label' => 'Disk',
            'value' => $meters['Disk'] . '%',
            'hint' => $diskUsed && $diskTotal ? $diskUsed . ' of ' . $diskTotal : 'at the last check',
        ];
    }
    if ($server->provider_server_type) {
        $sizeHint = $server->isResizing() ? 'moving to ' . $server->resizing_to : ($server->autoscale_enabled ? 'auto resize on' : 'auto resize off');
        if (!$server->isResizing() && $nextSpell !== null) {
            $sizeHint =
                $nextSpell->status === \App\Enums\SizeScheduleStatus::Up
                    ? 'back to ' . $nextSpell->from_server_type . ' on ' . $nextSpell->endsLabel()
                    : 'up to ' . $nextSpell->to_server_type . ' on ' . $nextSpell->startsLabel();
        }
        $capacityStats[] = ['label' => 'Size', 'value' => $server->provider_server_type, 'hint' => $sizeHint];
    }

    if (($provider['traffic_out'] ?? null) !== null) {
        $traffic = fn(int $bytes): string => $bytes >= 1024 ** 4
            ? rtrim(rtrim(number_format($bytes / 1024 ** 4, 1), '0'), '.') . ' TB'
            : number_format($bytes / 1024 ** 3, $bytes < 10 * 1024 ** 3 ? 1 : 0) . ' GB';
        $capacityStats[] = [
            'label' => 'Traffic out, this month',
            'value' => $traffic($provider['traffic_out']),
            'hint' => $provider['traffic_included'] ? 'of ' . $traffic($provider['traffic_included']) . ' included' : null,
        ];
    }

    $groupStatus = $serverItem['status'] === 'pending' ? 'pending' : ($server->needsRestart() ? 'warning' : $serverItem['status']);
    $groupState = $serverItem['state'] . ($server->needsRestart() ? ', restart needed' : '');
    $treeItems = [];
    foreach ($sites as $environments) {
        $site = $environments->first()->site;
        $children = [];
        foreach ($environments as $environment) {
            [$tone, $state] = match ($environment->status) {
                'active' => ['success', 'Live'],
                'provisioning' => ['pending', 'Being created'],
                'deploying' => ['running', 'Deploying'],
                'failed' => ['danger', 'Failed'],
                'stopped' => ['neutral', 'Stopped'],
                default => ['neutral', ucfirst(str_replace('_', ' ', (string) $environment->status))],
            };
            $children[] = [
                'name' =>
                    ($typeLabels[$environment->type] ?? ucfirst($environment->type)) . ($environment->type === 'preview' ? ': ' . $environment->name : ''),
                'meta' => array_values(array_filter([$environment->branch])),
                'status' => $tone,
                'state' => $state,
                'href' => $site ? route('environments.show', [$site->slug, $environment->slug]) : null,
            ];
        }
        $treeItems[] = [
            'name' => $site?->name ?? 'Removed site',
            'detail' => $site ? (string) parse_url($site->default_domain_url, PHP_URL_HOST) : null,
            'href' => $site ? route('sites.show', $site->slug) : null,
            'childrenLabel' => 'Environments',
            'children' => $children,
        ];
    }
    $metrics = array_values(
        array_filter([
            $usage !== null ? ['label' => 'CPU', 'value' => $usage['cpu_avg']] : null,
            isset($meters['Memory']) ? ['label' => 'Memory', 'value' => $meters['Memory']] : null,
            isset($meters['Disk']) ? ['label' => 'Disk', 'value' => $meters['Disk']] : null,
        ]),
    );
    $treeGroups = [
        [
            'name' => $server->name,
            'icon' => 'lucide:server',
            'mono' => true,
            'tag' => 'Dedicated',
            'status' => $groupStatus,
            'state' => $groupState,
            'metrics' => $metrics,
            'itemsLabel' => 'Sites on ' . $server->name,
            'items' => $treeItems,
        ],
    ];
@endphp
<x-app-layout :title="$server->name">
    <x-lifna::page-header :title="$server->name" :breadcrumbs="[['label' => 'Servers', 'url' => route('servers.index')], ['label' => $server->name]]">
        <x-slot:meta>
            <span class="flex items-center gap-1.5"><x-lifna::status-dot :tone="$groupStatus === 'pending' ? 'neutral' : $groupStatus" :label="$groupState" />{{ $groupState }}</span>
            @if ($placeLabel !== '')
                <span class="flex items-center gap-1.5" data-server-provider="{{ $server->provider }}">
                    @if ($server->provider !== 'manual')
                        <x-lifna::brand-logo :brand="$server->provider" size="sm" />
                    @endif
                    {{ $placeLabel }}
                </span>
            @endif
            @if ($specLabel !== '')
                <span class="font-mono text-xs">{{ $specLabel }}</span>
            @endif
            @if ($costLabel)
                <span>{{ $costLabel }}</span>
            @endif
        </x-slot:meta>
        <x-slot:actions>
            @if ($canManage && $server->canResize())
                <x-lifna::button variant="secondary" icon="lucide:scaling" :href="route('servers.size', $server)">Resize</x-lifna::button>
            @endif
            @unless ($ordered)
                <x-lifna::dropdown id="server-more" icon="lucide:ellipsis" ariaLabel="More server actions" align="right">
                    @if ($canManage && $server->canResize())
                        <x-lifna::dropdown-item :href="route('servers.size', $server)"
                            icon="lucide:trending-up">{{ 'Auto resize: ' . ($server->autoscale_enabled ? 'on' : 'off') }}</x-lifna::dropdown-item>
                        @if ($server->cover_enabled || \App\Services\Billing\FeeTerms::coverOffered())
                            <x-lifna::dropdown-item :href="route('servers.size', $server)"
                                icon="lucide:shield-check">{{ '24/7 cover: ' . ($server->cover_enabled ? 'on' : 'off') }}</x-lifna::dropdown-item>
                        @endif
                    @endif
                    @if ($server->takesLiveSites())
                        <x-lifna::dropdown-item :href="route('sites.create', ['server' => $server->id])" icon="lucide:plus">New site on this server</x-lifna::dropdown-item>
                    @endif
                    @if ($canGive)
                        <x-lifna::dropdown-item :href="route('servers.transfer', $server)" icon="lucide:arrow-right-left">Move to a new owner</x-lifna::dropdown-item>
                    @endif
                </x-lifna::dropdown>
            @endunless
        </x-slot:actions>
    </x-lifna::page-header>

    <div class="space-y-6">
        <div data-server-health>
            <x-lifna::health-summary title="Is the server healthy?" :items="$healthItems" reviewLabel="Resize" />
        </div>

        <section aria-labelledby="server-capacity-heading" data-server-capacity>
            <div class="mb-3 flex flex-wrap items-baseline gap-x-2">
                <h2 id="server-capacity-heading" class="text-sm font-semibold text-fg">{{ $usage !== null ? 'Capacity, last 24 hours' : 'Capacity' }}</h2>
                <span class="text-xs text-fg-muted">Figures are for the whole server, shared by every site on it.</span>
            </div>
            @if ($capacityStats === [])
                <p class="text-sm text-fg-muted">This server has not reported its memory and disk yet.</p>
            @else
                <x-lifna::stats :items="$capacityStats" />
            @endif
        </section>

        @unless ($ordered)
            <section aria-label="Usage graphs" data-server-usage="{{ route('servers.usage', $server) }}" aria-live="polite" class="min-h-48">
                <p class="py-16 text-center text-sm text-fg-muted">Loading graphs…</p>
            </section>
        @endunless

        @if ($backupStats !== [])
            <section aria-labelledby="server-backups-heading" data-server-backups>
                <div class="mb-3 flex flex-wrap items-baseline gap-x-2">
                    <h2 id="server-backups-heading" class="text-sm font-semibold text-fg">{{ $server->providerLabel() }} backups</h2>
                    <span class="text-xs text-fg-muted">Copies of the whole server. Each site also has its own backups on its Backups page.</span>
                </div>
                <x-lifna::stats :items="$backupStats" />
            </section>
        @endif

        @if ($stack !== [])
            <section aria-labelledby="server-stack-heading" data-server-stack>
                <h2 id="server-stack-heading" class="mb-3 text-sm font-semibold text-fg">Tech stack</h2>
                <dl class="grid grid-cols-2 gap-px overflow-hidden rounded-card border border-line bg-surface shadow-surface lg:grid-cols-4">
                    @foreach ($stack as $item)
                        <div class="min-w-0 px-4 py-3 outline outline-1 outline-line">
                            <dt class="text-xs text-fg-muted">{{ $item['role'] }}</dt>
                            <dd class="mt-1 flex flex-wrap items-baseline gap-x-2">
                                <span class="text-sm font-medium text-fg">{{ $item['name'] }}</span>
                                @if ($item['versions'] !== [])
                                    <span class="font-mono text-xs text-fg-muted">{{ implode(', ', $item['versions']) }}</span>
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        @endif

        <section aria-labelledby="server-sites-heading" data-server-sites>
            <h2 id="server-sites-heading" class="mb-3 text-sm font-semibold text-fg">What runs here</h2>
            @if ($updatePreviews > 0)
                <p class="mb-3 text-sm text-fg-muted">
                    {{ $updatePreviews . ' security update ' . str('preview')->plural($updatePreviews) . ($updatePreviews === 1 ? ' runs' : ' run') }}
                    here, for trying updates before they go live.</p>
            @endif
            @if ($sites->isEmpty())
                <x-lifna::empty-state icon="lucide:globe" title="No sites here yet" :description="$server->takesLiveSites()
                    ? 'Choose this server when you create a site to run it here.'
                    : 'This server is kept for previews and staging.'" :level="3">
                    @if (!$ordered && $server->takesLiveSites())
                        <x-slot:action>
                            <x-lifna::button variant="secondary" icon="lucide:plus" :href="route('sites.create', ['server' => $server->id])">New site on this server</x-lifna::button>
                        </x-slot:action>
                    @endif
                </x-lifna::empty-state>
            @else
                <x-lifna::resource-tree :groups="$treeGroups" :columns="3" :level="3" />
            @endif
        </section>
    </div>

    <script>
        (function() {
            const section = document.querySelector('[data-server-usage]');
            if (!section) return;

            async function load(range) {
                const url = new URL(section.dataset.serverUsage, window.location.href);
                if (range) url.searchParams.set('range', range);
                section.style.minHeight = section.offsetHeight + 'px';
                try {
                    const response = await fetch(url, {
                        headers: {
                            Accept: 'text/html'
                        }
                    });
                    if (!response.ok) throw new Error(response.status);
                    section.innerHTML = await response.text();
                } catch (e) {
                    section.innerHTML = '<p class="py-16 text-center text-sm text-danger-fg">Could not load the graphs. Reload the page to try again.</p>';
                }
                section.style.minHeight = '';
                section.querySelectorAll('[data-usage-range-button]').forEach((button) => {
                    button.addEventListener('click', async () => {
                        await load(button.dataset.usageRangeButton);
                        section.querySelector('[data-usage-range-button="' + button.dataset.usageRangeButton + '"]')?.focus();
                    });
                });
            }
            load();
        })();
    </script>
</x-app-layout>
