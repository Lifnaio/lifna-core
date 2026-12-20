<x-app-layout title="All Sites (Admin)">
    <x-page-header title="All sites" subtitle="System-wide site inventory, health, and usage." icon="lucide:server-cog">
        <x-slot:actions>
            <x-button :href="route('admin.users')" variant="ghost" size="sm" icon="lucide:users">Users</x-button>
            <x-button :href="route('admin.agencies')" variant="ghost" size="sm" icon="lucide:building-2">Agencies</x-button>
        </x-slot:actions>
    </x-page-header>

    @php
        $formatBytes = function (int|float|null $bytes): string {
            $bytes = (float) ($bytes ?? 0);
            $units = ['B', 'KB', 'MB', 'GB', 'TB'];
            $unit = 0;

            while ($bytes >= 1024 && $unit < count($units) - 1) {
                $bytes /= 1024;
                $unit++;
            }

            return round($bytes, $unit === 0 ? 0 : 1) . ' ' . $units[$unit];
        };

        $statCards = [
            ['label' => 'Total sites', 'value' => $stats['total_sites'], 'icon' => 'lucide:globe', 'tone' => 'purple'],
            ['label' => 'Active sites', 'value' => $stats['active_sites'], 'icon' => 'lucide:check-circle-2', 'tone' => 'success'],
            [
                'label' => 'Unhealthy envs',
                'value' => $stats['unhealthy_environments'],
                'icon' => 'lucide:activity',
                'tone' => $stats['unhealthy_environments'] > 0 ? 'danger' : 'success',
            ],
            [
                'label' => 'Over limit',
                'value' => $stats['over_limit_sites'],
                'icon' => 'lucide:gauge',
                'tone' => $stats['over_limit_sites'] > 0 ? 'warning' : 'success',
            ],
            ['label' => 'Storage tracked', 'value' => $formatBytes($stats['storage_bytes']), 'icon' => 'lucide:hard-drive', 'tone' => 'info'],
        ];

        $toneClasses = [
            'purple' => 'bg-accent-soft text-accent-fg ring-accent-line',
            'success' => 'bg-success-soft text-success-fg ring-success-line',
            'warning' => 'bg-warning-soft text-warning-fg ring-warning-line',
            'danger' => 'bg-danger-soft text-danger-fg ring-danger-line',
            'info' => 'bg-info-soft text-info-fg ring-info-line',
        ];
    @endphp

    <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
        @foreach ($statCards as $stat)
            <div class="rounded-2xl border border-line bg-surface p-4 shadow-sm">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-xs font-semibold uppercase tracking-wider text-fg-muted">{{ $stat['label'] }}</p>
                    <span class="inline-flex h-9 w-9 items-center justify-center rounded-xl ring-1 {{ $toneClasses[$stat['tone']] }}">
                        <iconify-icon icon="{{ $stat['icon'] }}" class="text-lg"></iconify-icon>
                    </span>
                </div>
                <p class="mt-2 text-2xl font-bold text-fg">{{ $stat['value'] }}</p>
            </div>
        @endforeach
    </div>

    <x-card padding="p-0">
        <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
            <table class="min-w-full divide-y divide-line">
                <thead class="bg-subtle">
                    <tr>
                        <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Site</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Owner</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Health</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Storage</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Traffic</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Billing</th>
                        <th class="px-5 py-2 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Updated</th>
                        <th class="px-5 py-2 text-right text-xs font-semibold uppercase tracking-wider text-fg-muted">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($sites as $site)
                        @php
                            $usage = $site->currentUsage;
                            $storageBytes = (int) (($usage?->db_size_bytes ?? 0) + ($usage?->files_size_bytes ?? 0));
                            $latestHealthCheck = $site->environments->pluck('last_health_check_at')->filter()->sortDesc()->first();
                            $problemEnv = $site->environments->first(fn($env) => $env->status === 'failed' || $env->health_ok === false);
                            $siteTone = match ($site->status) {
                                'active' => 'success',
                                'provisioning' => 'info',
                                'failed', 'deleting' => 'danger',
                                'billing_required' => 'warning',
                                default => 'neutral',
                            };
                            $healthTone = $site->unhealthy_environments_count > 0 ? 'danger' : ($site->healthy_environments_count > 0 ? 'success' : 'neutral');
                            $billingTone = match ($site->billing_status) {
                                'active' => 'success',
                                'exempt' => 'success',
                                'server' => 'neutral',
                                'past_due', 'grace_period' => 'warning',
                                'restricted', 'suspended', 'cancelled' => 'danger',
                                default => 'neutral',
                            };
                        @endphp
                        <tr class="hover:bg-subtle">
                            <td class="px-5 py-3 align-top">
                                <div class="flex items-start gap-3">
                                    <span class="mt-0.5 inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-xl bg-subtle text-fg-muted">
                                        <iconify-icon icon="lucide:globe-2" class="text-lg"></iconify-icon>
                                    </span>
                                    <div class="min-w-0">
                                        <a href="{{ route('sites.show', $site->slug) }}" class="text-sm font-semibold text-fg hover:text-accent-fg">
                                            {{ $site->name }}
                                        </a>
                                        <p class="font-mono text-xs text-fg-muted">{{ $site->slug }}</p>
                                        <div class="mt-1 flex flex-wrap gap-1.5">
                                            <x-badge :tone="$siteTone">{{ str_replace('_', ' ', $site->status) }}</x-badge>
                                            <x-badge tone="neutral">{{ $site->environments_count }} envs</x-badge>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-3 align-top">
                                <p class="text-sm font-medium text-fg-muted">{{ $site->user->name ?? 'No owner' }}</p>
                                <p class="text-xs text-fg-muted">{{ $site->user->email ?? '—' }}</p>
                                @if ($site->agency)
                                    <p class="mt-1 text-xs text-fg-muted">{{ $site->agency->name }}</p>
                                @endif
                            </td>
                            <td class="px-5 py-3 align-top">
                                <x-badge :tone="$healthTone" icon="{{ $site->unhealthy_environments_count > 0 ? 'lucide:circle-alert' : 'lucide:activity' }}">
                                    {{ $site->healthy_environments_count }}/{{ $site->environments_count }} healthy
                                </x-badge>
                                @if ($problemEnv)
                                    <p class="mt-2 max-w-56 text-xs text-danger-fg">
                                        {{ $problemEnv->name }}: {{ $problemEnv->health_message ?: str_replace('_', ' ', $problemEnv->status) }}
                                    </p>
                                @elseif ($latestHealthCheck)
                                    <p class="mt-2 text-xs text-fg-muted">Checked {{ $latestHealthCheck->diffForHumans() }}</p>
                                @else
                                    <p class="mt-2 text-xs text-fg-muted">No health check yet</p>
                                @endif
                            </td>
                            <td class="px-5 py-3 align-top">
                                <p class="font-mono text-sm text-fg-muted">{{ $usage ? $formatBytes($storageBytes) : 'Unknown' }}</p>
                                @if ($usage)
                                    <p class="mt-1 text-xs text-fg-muted">
                                        DB {{ $formatBytes($usage->db_size_bytes) }} · Files {{ $formatBytes($usage->files_size_bytes) }}
                                    </p>
                                    @if ($usage->over_limit || $usage->hasAnyWarning())
                                        <x-badge class="mt-2" :tone="$usage->over_limit ? 'danger' : 'warning'">
                                            {{ $usage->over_limit ? 'Over limit' : 'Warning' }}
                                        </x-badge>
                                    @endif
                                @else
                                    <p class="mt-1 text-xs text-fg-muted">Awaiting usage collection</p>
                                @endif
                            </td>
                            <td class="px-5 py-3 align-top">
                                <p class="font-mono text-sm text-fg-muted">{{ number_format($usage?->visits ?? 0) }} visits</p>
                                <p class="mt-1 text-xs text-fg-muted">{{ $formatBytes($usage?->bandwidth_bytes ?? 0) }} bandwidth</p>
                                @if ($usage?->recorded_at)
                                    <p class="mt-1 text-xs text-fg-subtle">Measured {{ $usage->recorded_at->diffForHumans() }}</p>
                                @endif
                            </td>
                            <td class="px-5 py-3 align-top">
                                <x-badge
                                    :tone="$billingTone">{{ $site->isBillingExempt() ? 'No billing' : ($site->isServerBilled() ? 'server plan' : str_replace('_', ' ', $site->billing_status)) }}</x-badge>
                                <p class="mt-2 text-xs text-fg-muted">{{ $site->php_version }} · MariaDB</p>
                            </td>
                            <td class="px-5 py-3 align-top text-xs text-fg-muted">
                                <p>{{ $site->updated_at->diffForHumans() }}</p>
                                <p class="mt-1">Created {{ $site->created_at->format('d M Y') }}</p>
                            </td>
                            <td class="px-5 py-3 align-top">
                                <div class="flex flex-wrap justify-end gap-2">
                                    <x-button :href="route('sites.show', $site->slug)" size="sm" variant="secondary" icon="lucide:external-link">View</x-button>
                                    <form method="POST" action="{{ route('admin.sites.billing-exemption', $site) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="billing_exempt" value="{{ $site->isBillingExempt() ? '0' : '1' }}">
                                        @if ($site->isBillingExempt())
                                            <x-button size="sm" variant="secondary" icon="lucide:credit-card">Charge normally</x-button>
                                        @else
                                            <x-button size="sm" variant="secondary" icon="lucide:badge-pound-sterling">Make free</x-button>
                                        @endif
                                    </form>
                                    <x-button :href="route('admin.sites.confirm-delete', $site)" size="sm" variant="danger" icon="lucide:trash-2">Delete</x-button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>

    <div class="mt-4">{{ $sites->links() }}</div>
</x-app-layout>
