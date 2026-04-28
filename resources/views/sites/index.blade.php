<x-app-layout title="Sites">
    <x-page-header title="Sites" subtitle="Drupal sites you manage on Lifna." icon="lucide:globe">
        <x-slot:actions>
            <x-button :href="route('sites.create')" icon="lucide:plus">New site</x-button>
        </x-slot:actions>
    </x-page-header>

    @if($sites->isEmpty())
    <x-card>
        <x-empty-state icon="lucide:globe" title="No sites yet"
                       description="Spin up a new Drupal site in about 60 seconds. Start with a fresh Drupal CMS or import an existing GitHub/GitLab repo.">
            <x-slot:action>
                <x-button :href="route('sites.create')" icon="lucide:plus">Create your first site</x-button>
            </x-slot:action>
        </x-empty-state>
    </x-card>
    @else
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
        @foreach($sites as $site)
        @php
            $statusTone = match ($site->status) {
                'active' => 'success',
                'provisioning' => 'info',
                'failed' => 'danger',
                'billing_required' => 'warning',
                default => 'neutral',
            };
            $billingLabel = $site->billing_status === 'active' ? '£25/mo' : ($site->isInTrialPeriod() ? 'Free trial' : 'Free');
        @endphp
        <a href="{{ route('sites.show', $site->slug) }}"
           class="group bg-white rounded-2xl border border-slate-200 hover:border-purple-300 hover:shadow-md shadow-sm transition-all p-5 block">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <p class="text-base font-semibold text-slate-900 group-hover:text-purple-800 truncate">{{ $site->name }}</p>
                    <p class="text-xs text-slate-500 mt-0.5 truncate font-mono">{{ $site->slug }}.{{ config('lifna.domain') }}</p>
                </div>
                <x-badge :tone="$statusTone" :pulse="$site->status === 'provisioning'">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</x-badge>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-2 text-xs">
                <div>
                    <dt class="text-slate-500">Plan</dt>
                    <dd class="text-slate-700 font-medium mt-0.5">{{ $billingLabel }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Last deploy</dt>
                    <dd class="text-slate-700 font-medium mt-0.5">{{ $site->last_deploy_at ? $site->last_deploy_at->diffForHumans() : '—' }}</dd>
                </div>
            </dl>
            <div class="mt-4 pt-3 border-t border-slate-100 flex items-center justify-between text-xs">
                <span class="text-slate-500">{{ $site->preview_env_count }} preview env{{ $site->preview_env_count === 1 ? '' : 's' }}</span>
                <span class="text-purple-700 font-medium group-hover:text-purple-900">Manage →</span>
            </div>
        </a>
        @endforeach
    </div>
    <div class="mt-4">{{ $sites->links() }}</div>
    @endif
</x-app-layout>
