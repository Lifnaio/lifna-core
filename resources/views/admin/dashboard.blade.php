<x-app-layout title="Admin Dashboard">
    <x-page-header title="Admin dashboard" subtitle="Platform-wide stats and operational shortcuts." icon="lucide:shield" />

    @php
        $serverOrders = \App\Models\Server::awaitingApproval()->count();
    @endphp
    @if ($serverOrders > 0)
        <x-alert tone="info" title="{{ $serverOrders }} dedicated server {{ \Illuminate\Support\Str::plural('order', $serverOrders) }} waiting for approval"
            class="mb-4" data-server-orders-alert>
            Customers can't use a server until you approve it. <a href="{{ route('admin.servers') }}" class="font-semibold underline">Review orders</a>
        </x-alert>
    @endif

    @php
        $cards = [
            [
                'label' => 'Total users',
                'value' => $stats['total_users'],
                'sub' => 'all-time signups',
                'icon' => 'lucide:users',
                'tone' => 'purple',
                'href' => route('admin.users'),
            ],
            [
                'label' => 'Total sites',
                'value' => $stats['total_sites'],
                'sub' => $stats['active_sites'] . ' paying',
                'icon' => 'lucide:globe',
                'tone' => 'purple',
                'href' => route('admin.sites'),
            ],
            ['label' => 'Agencies', 'value' => $stats['total_agencies'], 'sub' => 'partner accounts', 'icon' => 'lucide:building-2', 'tone' => 'info'],
            [
                'label' => 'Open tickets',
                'value' => $stats['open_tickets'],
                'sub' => $stats['open_tickets'] === 0 ? 'all clear' : 'awaiting reply',
                'icon' => 'lucide:life-buoy',
                'tone' => $stats['open_tickets'] > 0 ? 'info' : 'success',
                'href' => route('admin.support.index'),
            ],
            [
                'label' => 'Failed deploys 24h',
                'value' => $stats['failed_deploys_24h'],
                'sub' => $stats['failed_deploys_24h'] === 0 ? 'all green' : 'needs attention',
                'icon' => 'lucide:rocket',
                'tone' => $stats['failed_deploys_24h'] > 0 ? 'danger' : 'success',
            ],
            [
                'label' => 'Backup failures 24h',
                'value' => $stats['failed_backups_24h'],
                'sub' => $stats['unverified_backups'] . ' awaiting verification',
                'icon' => 'lucide:archive-x',
                'tone' => $stats['failed_backups_24h'] > 0 ? 'danger' : 'success',
            ],
            [
                'label' => 'Projected MRR',
                'value' => '£' . number_format($stats['projected_mrr_pence'] / 100, 0),
                'sub' => $stats['active_sites'] . ' × £' . number_format(config('lifna.base_price_pence') / 100, 0),
                'icon' => 'lucide:trending-up',
                'tone' => 'purple',
            ],
        ];
        $toneRing = [
            'purple' => 'bg-purple-100 text-purple-700',
            'success' => 'bg-emerald-100 text-emerald-700',
            'warning' => 'bg-amber-100 text-amber-700',
            'danger' => 'bg-red-100 text-red-700',
            'info' => 'bg-blue-100 text-blue-700',
            'neutral' => 'bg-slate-100 text-slate-700',
        ];
    @endphp
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-6">
        @foreach ($cards as $stat)
            @php $cardCls = 'block bg-white rounded-2xl border border-slate-200 hover:border-slate-300 shadow-sm p-4 transition-colors focus:outline-none focus:ring-2 focus:ring-purple-500/30'; @endphp
            @if (!empty($stat['href']))
                <a href="{{ $stat['href'] }}" class="{{ $cardCls }} hover:shadow">@include('partials.stat-card-body', ['stat' => $stat, 'toneRing' => $toneRing])</a>
            @else
                <div class="{{ $cardCls }}">@include('partials.stat-card-body', ['stat' => $stat, 'toneRing' => $toneRing])</div>
            @endif
        @endforeach
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 mb-5">
        <x-card title="Recent sites" padding="p-0">
            <x-slot:actions><a href="{{ route('admin.sites') }}"
                    class="text-xs text-purple-700 hover:text-purple-900 font-medium focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded px-1">View
                    all →</a></x-slot:actions>
            @if ($recentSites->isEmpty())
                <x-empty-state icon="lucide:globe" title="No sites yet" />
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($recentSites as $site)
                        <li class="flex items-center justify-between px-5 py-2.5 text-sm gap-3">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900 truncate">{{ $site->name }}</p>
                                <p class="text-xs text-slate-500 truncate">{{ $site->user->email ?? '—' }}</p>
                            </div>
                            @php
                                $bt = match ($site->billing_status) {
                                    'active' => 'success',
                                    'exempt' => 'success',
                                    'server' => 'neutral',
                                    'past_due' => 'warning',
                                    'restricted', 'suspended' => 'danger',
                                    default => 'neutral',
                                };
                            @endphp
                            <x-badge :tone="$bt">{{ $site->isServerBilled() ? 'server plan' : str_replace('_', ' ', $site->billing_status) }}</x-badge>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card title="Open tickets" padding="p-0">
            <x-slot:actions><a href="{{ route('admin.support.index') }}"
                    class="text-xs text-purple-700 hover:text-purple-900 font-medium focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded px-1">View
                    all →</a></x-slot:actions>
            @if ($openTickets->isEmpty())
                <x-empty-state icon="lucide:life-buoy" title="No open tickets" description="All customer queries have been resolved." />
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($openTickets as $ticket)
                        <a href="{{ route('admin.support.show', $ticket->id) }}"
                            class="flex items-center justify-between px-5 py-2.5 text-sm hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-purple-500/30 gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-slate-900 truncate">{{ $ticket->subject }}</p>
                                <p class="text-xs text-slate-500 truncate">{{ $ticket->user->email ?? '—' }} · {{ $ticket->reference }}</p>
                            </div>
                            <x-badge tone="info">{{ str_replace('_', ' ', $ticket->status) }}</x-badge>
                        </a>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card title="Failed deploys (24h)" padding="p-0">
            <x-slot:actions>
                @if ($failedDeploys->isNotEmpty())
                    <x-badge tone="danger">{{ $failedDeploys->count() }}</x-badge>
                @endif
            </x-slot:actions>
            @if ($failedDeploys->isEmpty())
                <x-empty-state icon="lucide:check-circle-2" title="All deploys healthy" description="No failed deployments in the last 24 hours." />
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($failedDeploys as $action)
                        <li class="px-5 py-2.5 text-sm">
                            <div class="flex items-center gap-2">
                                <iconify-icon icon="lucide:x-circle" class="text-red-600 text-base flex-shrink-0"></iconify-icon>
                                <a href="{{ route('actions.show', [$action->site->slug, $action->id]) }}"
                                    class="font-medium text-slate-900 truncate hover:text-purple-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded">
                                    {{ $action->site?->name ?? '—' }} / {{ $action->environment?->name ?? '—' }}
                                </a>
                            </div>
                            @if ($action->message)
                                <p class="text-xs text-slate-600 mt-1 ml-6 line-clamp-2">{{ $action->message }}</p>
                            @endif
                            <p class="text-xs text-slate-500 mt-1 ml-6">{{ $action->created_at->diffForHumans() }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card title="Discount applications" padding="p-0">
            <x-slot:actions><a href="{{ route('admin.discount-applications') }}"
                    class="text-xs text-purple-700 hover:text-purple-900 font-medium focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded px-1">Review
                    →</a></x-slot:actions>
            <x-empty-state icon="lucide:percent" title="Discount queue" description="Review pending agency discount requests." />
        </x-card>

        <x-card title="Backup status" padding="p-0">
            <div class="px-5 py-3 border-b border-slate-100 text-xs text-slate-600">
                Control plane:
                @if ($controlPlaneBackup)
                    <span
                        class="font-medium {{ $controlPlaneBackup->status === 'complete' ? 'text-emerald-700' : 'text-red-700' }}">{{ $controlPlaneBackup->status }}</span>
                    · {{ $controlPlaneBackup->verified_at ? 'integrity verified' : 'not verified' }}
                    · {{ $controlPlaneBackup->created_at->diffForHumans() }}
                @else
                    <span class="font-medium text-amber-700">no snapshot yet</span>
                @endif
            </div>
            @if ($recentBackups->isEmpty())
                <x-empty-state icon="lucide:archive" title="No backup history" />
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($recentBackups as $backup)
                        <li class="px-5 py-2.5 text-sm flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900 truncate">{{ $backup->site?->name }} / {{ $backup->environment?->name }}</p>
                                <p class="text-xs text-slate-500">{{ ucfirst($backup->retention_tier) }} ·
                                    {{ $backup->verified_at ? 'integrity verified' : 'not verified' }} · {{ $backup->created_at->diffForHumans() }}</p>
                            </div>
                            <x-badge :tone="$backup->status === 'complete' && $backup->offsite_status === 'complete' ? 'success' : 'danger'">{{ $backup->status === 'complete' ? $backup->offsite_status : $backup->status }}</x-badge>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        @foreach ([[route('admin.sites'), 'lucide:globe', 'All sites', 'Manage all hosted sites'], [route('admin.users'), 'lucide:users', 'Users', 'View and manage users'], [route('admin.servers'), 'lucide:server', 'Servers', 'Add and manage Pods'], [route('admin.interest'), 'lucide:mail-plus', 'Interest', 'Review early access leads'], [route('admin.discount-applications'), 'lucide:percent', 'Discount applications', 'Review agency discount requests']] as [$href, $icon, $title, $desc])
            <a href="{{ $href }}"
                class="group bg-white rounded-2xl border border-slate-200 hover:border-purple-300 hover:shadow-md shadow-sm transition-all p-5 block focus:outline-none focus:ring-2 focus:ring-purple-500/30">
                <iconify-icon icon="{{ $icon }}" class="text-purple-700 text-xl"></iconify-icon>
                <h3 class="font-semibold text-slate-900 text-sm mt-3 group-hover:text-purple-800">{{ $title }}</h3>
                <p class="text-xs text-slate-500 mt-1">{{ $desc }}</p>
            </a>
        @endforeach
    </div>
</x-app-layout>
