@php
    $ordered = $server->isAwaitingApproval();
    $typeLabels = ['production' => 'Live site', 'development' => 'Test', 'preview' => 'Preview'];
@endphp
<x-app-layout :title="$server->name">
    <x-page-header :title="$server->name" icon="lucide:server" :breadcrumbs="[['label' => 'Servers', 'url' => route('servers.index')], ['label' => $server->name]]">
        <x-slot:meta>
            <x-badge :tone="$ordered ? 'purple' : $server->statusTone()">{{ $ordered ? 'Order received' : $server->statusLabel() }}</x-badge>
            <span>{{ $server->provider === 'manual' ? 'Connected by you' : 'Run by Lifna on ' . $server->providerLabel() }}{{ $server->provider_location ? ' · ' . $server->provider_location : '' }}</span>
        </x-slot:meta>
        @if ($server->canResize())
            <x-slot:actions>
                <x-button variant="secondary" icon="lucide:scaling" :href="route('servers.size', $server)">Resize</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <div class="space-y-5">
        <x-card title="Health" data-server-health>
            @if ($server->reboot_required)
                <x-alert tone="warning" title="Restart needed" class="mb-4">This server has updates that only take effect after a restart.</x-alert>
            @endif
            <dl class="grid gap-4 sm:grid-cols-3">
                <div>
                    <dt class="text-xs text-fg-muted">Status</dt>
                    <dd class="mt-1 text-sm text-fg">{{ $ordered ? 'Lifna is confirming your order' : $server->statusLabel() }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Last seen</dt>
                    <dd class="mt-1 text-sm text-fg">{{ $server->last_heartbeat_at ? $server->last_heartbeat_at->diffForHumans() : 'Not seen yet' }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Out-of-hours cover</dt>
                    <dd class="mt-1 text-sm text-fg">{{ $server->cover_enabled ? 'On' : 'Off' }}</dd>
                </div>
            </dl>
        </x-card>

        <x-card title="Capacity" subtitle="Figures are for the whole server, shared by every site on it." data-server-capacity>
            @if ($meters === [])
                <p class="text-sm text-fg-muted">This server has not reported its memory and disk yet.</p>
            @else
                <dl class="grid gap-4 sm:grid-cols-2">
                    @foreach ($meters as $meter => $percent)
                        <div class="grid min-w-0 grid-cols-[1fr_auto] items-baseline gap-x-1 gap-y-1 text-sm">
                            <dt class="text-fg-muted">{{ $meter }}</dt>
                            <dd class="font-mono tabular-nums text-fg">{{ $percent }}%</dd>
                            <dd class="col-span-2">
                                <div class="h-2 overflow-hidden rounded-full bg-subtle forced-colors:border forced-colors:border-[CanvasText]" role="meter"
                                    aria-label="{{ $meter }} used on {{ $server->name }}" aria-valuemin="0" aria-valuemax="100"
                                    aria-valuenow="{{ $percent }}" aria-valuetext="{{ $percent }} percent">
                                    <div class="h-full rounded-full bg-fg forced-colors:bg-[CanvasText]" style="width: {{ $percent }}%"></div>
                                </div>
                            </dd>
                        </div>
                    @endforeach
                </dl>
            @endif
            <p class="mt-4 text-xs text-fg-muted">
                @if ($server->provider_server_type)
                    Size <span class="font-mono text-fg">{{ $server->provider_server_type }}</span>.
                @endif
                @if ($server->isResizing())
                    Moving to <span class="font-mono text-fg">{{ $server->resizing_to }}</span>.
                @elseif ($server->autoscale_enabled)
                    Auto resize is on.
                @endif
            </p>
        </x-card>

        <x-card title="Sites on this server" data-server-sites>
            @if ($sites->isEmpty())
                <x-empty-state icon="lucide:globe" title="No sites here yet" description="Choose this server when you create a site to run it here." />
            @else
                <ul role="list" class="space-y-4">
                    @foreach ($sites as $environments)
                        @php($site = $environments->first()->site)
                        <li>
                            @if ($site)
                                <a href="{{ route('sites.show', $site->slug) }}"
                                    class="break-words text-sm font-semibold text-fg hover:underline">{{ $site->name }}</a>
                            @else
                                <span class="text-sm font-semibold text-fg">Removed site</span>
                            @endif
                            <ul role="list" class="mt-2 space-y-1 border-l border-line pl-4">
                                @foreach ($environments as $environment)
                                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 py-1">
                                        @if ($site)
                                            <a href="{{ route('environments.show', [$site->slug, $environment->slug]) }}"
                                                class="min-w-0 break-words text-sm text-fg hover:underline">{{ $environment->name }}</a>
                                        @else
                                            <span class="text-sm text-fg">{{ $environment->name }}</span>
                                        @endif
                                        <x-badge :tone="$environment->type === 'production' ? 'warning' : 'info'">{{ $typeLabels[$environment->type] ?? ucfirst($environment->type) }}</x-badge>
                                        <span class="ml-auto text-xs text-fg-muted">{{ ucfirst(str_replace('_', ' ', $environment->status)) }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>
</x-app-layout>
