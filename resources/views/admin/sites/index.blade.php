<x-app-layout title="All sites">
    <x-page-header title="All sites" subtitle="Every site on Lifna, whoever owns it." />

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

    @endphp

    <div class="space-y-4">
        <x-lifna::stats :items="[
            ['label' => 'Sites', 'value' => number_format($stats['total_sites']), 'hint' => $stats['active_sites'] . ' active'],
            ['label' => 'Unhealthy environments', 'value' => number_format($stats['unhealthy_environments']), 'hint' => 'failed or not answering'],
            ['label' => 'Over their limit', 'value' => number_format($stats['over_limit_sites']), 'hint' => 'this month'],
            ['label' => 'Storage tracked', 'value' => $formatBytes($stats['storage_bytes']), 'hint' => 'databases and files'],
        ]" />

        <form method="GET" action="{{ route('admin.sites') }}" role="search" class="flex flex-wrap items-center gap-2">
            <div class="min-w-0 basis-full sm:max-w-xs sm:flex-1 sm:basis-auto">
                <x-lifna::search-input id="site-search" name="q" :value="$search" label="Site, address or owner email" />
            </div>
            <label for="site-health" class="sr-only">Health</label>
            <x-lifna::select id="site-health" name="health" class="!w-auto">
                @foreach (['' => 'Any health', 'problem' => 'Has a problem', 'healthy' => 'No problems'] as $value => $label)
                    <option value="{{ $value }}" @selected($health === $value)>{{ $label }}</option>
                @endforeach
            </x-lifna::select>
            <x-button variant="secondary" type="submit">Filter</x-button>
        </form>

        <x-lifna::table caption="All sites" data-admin-sites>
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Site</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Owner</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Health</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Storage</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Traffic</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Billing</th>
                    <th scope="col" class="px-4 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($sites as $site)
                    @php
                        $usage = $site->currentUsage;
                        $storageBytes = (int) (($usage?->db_size_bytes ?? 0) + ($usage?->files_size_bytes ?? 0));
                        $latestHealthCheck = $site->environments->pluck('last_health_check_at')->filter()->sortDesc()->first();
                        $problemEnv = $site->environments->first(fn($env) => $env->status === 'failed' || $env->health_ok === false);
                        $goneLive = $site->environments->contains(fn($env) => $env->type === 'production' && $env->hasGoneLive());
                        $siteTone = match ($site->status) {
                            'active' => 'success',
                            'provisioning' => 'info',
                            'failed', 'deleting' => 'danger',
                            'billing_required' => 'warning',
                            default => 'neutral',
                        };
                        $healthTone = $site->unhealthy_environments_count > 0 ? 'danger' : ($site->healthy_environments_count > 0 ? 'success' : 'neutral');
                        $deal = $deals[$site->id] ?? null;
                        $discount = $site->isServerBilled() || $deal?->isFree() ? null : $deal;
                        $hasOwnDiscount = $discount?->targetType() === 'site';
                        $billingTone = match ($site->billing_status) {
                            'active' => 'success',
                            'exempt' => 'success',
                            'server' => 'neutral',
                            'past_due', 'grace_period' => 'warning',
                            'restricted', 'suspended', 'cancelled' => 'danger',
                            default => 'neutral',
                        };
                    @endphp
                    <tr class="relative align-top" data-admin-site="{{ $site->slug }}">
                        <td data-primary class="px-4 py-3 max-sm:!pr-14">
                            <a href="{{ route('sites.show', $site->slug) }}"
                                class="font-medium text-fg hover:underline hover:underline-offset-4">{{ $site->name }}</a>
                            <span class="mt-0.5 block font-mono text-xs text-fg-muted [overflow-wrap:anywhere]">{{ $site->slug }}</span>
                            <span class="mt-1 flex flex-wrap gap-1">
                                @if ($site->status !== 'active')
                                    <x-badge :tone="$siteTone">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</x-badge>
                                @endif
                                <span class="text-xs text-fg-muted">{{ $site->environments_count }} {{ Str::plural('environment', $site->environments_count) }}
                                    · PHP {{ $site->php_version }}</span>
                            </span>
                        </td>
                        <td data-label="Owner" class="px-4 py-3">
                            <div class="min-w-0">
                                {{ $site->user->name ?? 'No owner' }}
                                <span class="block text-xs text-fg-muted [overflow-wrap:anywhere]">{{ $site->user->email ?? 'None' }}</span>
                                @if ($site->agency)
                                    <span class="block text-xs text-fg-muted">{{ $site->agency->name }}</span>
                                @endif
                            </div>
                        </td>
                        <td data-label="Health" class="px-4 py-3">
                            <div class="min-w-0">
                                @if ($goneLive)
                                    <x-badge :tone="$healthTone">{{ $site->healthy_environments_count }}/{{ $site->environments_count }} healthy</x-badge>
                                @else
                                    <x-badge>Not live yet</x-badge>
                                @endif
                                @if (!$goneLive && $problemEnv && $problemEnv->status !== 'failed' && blank($problemEnv->health_message))
                                    <span class="mt-1 block text-xs text-fg-muted">Production has not finished a deployment</span>
                                @elseif ($problemEnv)
                                    <span class="mt-1 block max-w-56 text-xs text-danger-fg">{{ $problemEnv->name }}:
                                        {{ $problemEnv->health_message ?: str_replace('_', ' ', $problemEnv->status) }}</span>
                                @elseif ($latestHealthCheck)
                                    <span class="mt-1 block text-xs text-fg-muted">Checked {{ $latestHealthCheck->diffForHumans() }}</span>
                                @else
                                    <span class="mt-1 block text-xs text-fg-muted">No health check yet</span>
                                @endif
                            </div>
                        </td>
                        <td data-label="Storage" class="px-4 py-3">
                            <div class="min-w-0">
                                <span class="font-mono text-xs">{{ $usage ? $formatBytes($storageBytes) : 'Unknown' }}</span>
                                @if ($usage)
                                    <span class="block text-xs text-fg-muted">DB {{ $formatBytes($usage->db_size_bytes) }} · files
                                        {{ $formatBytes($usage->files_size_bytes) }}</span>
                                    @if ($usage->over_limit || $usage->hasAnyWarning())
                                        <x-badge class="mt-1" :tone="$usage->over_limit ? 'danger' : 'warning'">{{ $usage->over_limit ? 'Over limit' : 'Warning' }}</x-badge>
                                    @endif
                                @else
                                    <span class="block text-xs text-fg-muted">Awaiting usage collection</span>
                                @endif
                            </div>

                        </td>
                        <td data-label="Traffic" class="px-4 py-3">
                            <div class="min-w-0">
                                @if ($goneLive && $usage)
                                    <span
                                        class="text-xs">{{ $usage->unique_visitors === null ? 'Visitors not counted' : number_format($usage->unique_visitors) . ' visitors' }}</span>
                                    <span class="block text-xs text-fg-muted">{{ number_format($usage->visits) }} page views ·
                                        {{ $formatBytes($usage->bandwidth_bytes) }}</span>
                                @else
                                    <span class="text-xs">Not counted</span>
                                    <span
                                        class="block text-xs text-fg-muted">{{ $goneLive ? 'Awaiting usage collection' : 'Starts when Production is live' }}</span>
                                @endif
                                <span class="block text-xs text-fg-muted">Updated {{ $site->updated_at->diffForHumans() }}</span>
                            </div>

                        </td>
                        <td data-label="Billing" class="px-4 py-3">
                            <div class="min-w-0">
                                <x-badge
                                    :tone="$billingTone">{{ $site->isBillingExempt() ? 'No billing' : ($site->isServerBilled() ? 'Server plan' : ucfirst(str_replace('_', ' ', $site->billing_status))) }}</x-badge>
                                @if ($discount)
                                    <span class="mt-1 block text-xs text-fg" data-site-discount>{{ $discount->label() }}</span>
                                    <span class="block text-xs text-fg-muted">
                                        {{ $discount->durationLabel() }}
                                        @unless ($hasOwnDiscount)
                                            · {{ $discount->exists ? 'Given to the ' . $discount->targetType() : 'Agency discount' }}
                                        @endunless
                                    </span>
                                @endif
                                <span class="block text-xs text-fg-muted">Created {{ $site->created_at->format('j M Y') }}</span>
                            </div>

                        </td>
                        <td data-actions class="px-4 py-3 sm:text-right max-sm:absolute max-sm:right-2 max-sm:top-2 max-sm:!w-auto">
                            <x-lifna::dropdown :id="'site-menu-' . $site->id" icon="lucide:ellipsis" :ariaLabel="'Actions for ' . $site->name" align="right" size="sm" variant="ghost">
                                <x-lifna::dropdown-item :href="route('sites.show', $site->slug)" icon="lucide:eye">Open site</x-lifna::dropdown-item>
                                @unless ($site->isBillingExempt() || $site->isServerBilled())
                                    <x-lifna::dropdown-item :href="route('admin.billing-deals', ['target_type' => 'site', 'target' => $site->slug, 'kind' => 'percent'])"
                                        icon="lucide:badge-percent">{{ $hasOwnDiscount ? 'Change discount…' : 'Add discount…' }}</x-lifna::dropdown-item>
                                @endunless
                                <x-lifna::dropdown-item :icon="$site->isBillingExempt() ? 'lucide:credit-card' : 'lucide:badge-pound-sterling'"
                                    data-submit-form="site-billing-{{ $site->id }}">{{ $site->isBillingExempt() ? 'Charge normally' : 'Make free' }}</x-lifna::dropdown-item>
                                <x-lifna::dropdown-separator />
                                <x-lifna::dropdown-item :href="route('admin.sites.confirm-delete', $site)" icon="lucide:trash-2" :danger="true">Delete site…</x-lifna::dropdown-item>
                            </x-lifna::dropdown>
                            <form id="site-billing-{{ $site->id }}" method="POST" action="{{ route('admin.sites.billing-exemption', $site) }}"
                                class="hidden">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="billing_exempt" value="{{ $site->isBillingExempt() ? '0' : '1' }}">
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-fg-muted">No sites match.</td>
                    </tr>
                @endforelse
            </tbody>
        </x-lifna::table>
        <div>{{ $sites->links() }}</div>
    </div>
</x-app-layout>
