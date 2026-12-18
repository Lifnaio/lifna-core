<x-app-layout :title="$isAdmin ? 'All Sites' : 'Sites'">
    <x-page-header :title="$isAdmin ? 'All sites' : 'Sites'" :subtitle="$isAdmin ? 'System-wide Drupal sites and account ownership.' : 'Drupal sites you manage on Lifna.'" icon="lucide:globe">
        <x-slot:actions>
            <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($sites->isEmpty())
        <x-card>
            <x-empty-state icon="lucide:globe" :title="$isAdmin ? 'No sites on the system yet' : 'No sites yet'" :description="$isAdmin
                ? 'Customer sites will appear here as they are created.'
                : 'Spin up a new Drupal site in about 60 seconds. Start with a fresh Drupal CMS or import an existing GitHub repo.'">
                <x-slot:action>
                    <x-button :href="route('sites.create')" icon="lucide:plus">Create your first site</x-button>
                </x-slot:action>
            </x-empty-state>
        </x-card>
    @elseif ($isAdmin)
        <x-card padding="p-0">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-100">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Site</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">User</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Agency</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Envs</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Usage</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Updated</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($sites as $site)
                            @php
                                $statusTone = match ($site->status) {
                                    'active' => 'success',
                                    'provisioning' => 'info',
                                    'failed', 'deleting' => 'danger',
                                    'billing_required' => 'warning',
                                    default => 'neutral',
                                };
                                $billingTone = match ($site->billing_status) {
                                    'active' => 'success',
                                    'exempt' => 'success',
                                    'server' => 'neutral',
                                    'past_due', 'grace_period' => 'warning',
                                    'restricted', 'suspended', 'cancelled' => 'danger',
                                    default => 'neutral',
                                };
                            @endphp
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-3">
                                    <a href="{{ route('sites.show', $site->slug) }}"
                                        class="text-sm font-semibold text-slate-900 hover:text-purple-700">{{ $site->name }}</a>
                                    <p class="font-mono text-xs text-slate-500">{{ $site->custom_domain ?: $site->slug . '.' . config('lifna.domain') }}</p>
                                </td>
                                <td class="px-5 py-3">
                                    <p class="text-sm font-medium text-slate-900">{{ $site->user->name ?? 'No owner' }}</p>
                                    <p class="text-xs text-slate-500">{{ $site->user->email ?? '—' }}</p>
                                </td>
                                <td class="px-5 py-3 text-sm text-slate-600">
                                    {{ $site->agency->name ?? '—' }}
                                </td>
                                <td class="px-5 py-3">
                                    <div class="flex flex-wrap gap-1.5">
                                        <x-badge :tone="$statusTone">{{ str_replace('_', ' ', $site->status) }}</x-badge>
                                        <x-badge
                                            :tone="$billingTone">{{ $site->isServerBilled() ? 'server plan' : str_replace('_', ' ', $site->billing_status) }}</x-badge>
                                    </div>
                                </td>
                                <td class="px-5 py-3 font-mono text-sm text-slate-700">{{ $site->environments_count }}</td>
                                <td class="px-5 py-3 text-sm text-slate-600">
                                    @if ($site->currentUsage)
                                        {{ number_format($site->currentUsage->visits) }} visits
                                        @if ($site->currentUsage->over_limit)
                                            <x-badge class="ml-2" tone="danger">Over limit</x-badge>
                                        @elseif ($site->currentUsage->hasAnyWarning())
                                            <x-badge class="ml-2" tone="warning">Warning</x-badge>
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-5 py-3 text-xs text-slate-500">{{ $site->updated_at->diffForHumans() }}</td>
                                <td class="px-5 py-3 text-right">
                                    <x-button :href="route('sites.show', $site->slug)" size="sm" variant="secondary" icon="lucide:external-link">Open</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>
        <div class="mt-4">{{ $sites->links() }}</div>
    @else
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            @foreach ($sites as $site)
                @include('sites._site_card', ['site' => $site])
            @endforeach
        </div>
        <div class="mt-4">{{ $sites->links() }}</div>
    @endif
</x-app-layout>
