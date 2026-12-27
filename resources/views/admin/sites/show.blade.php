<x-app-layout :title="$site->name">
    <x-page-header :title="$site->name" :breadcrumbs="[['label' => 'Sites', 'url' => route('admin.sites')], ['label' => $site->name]]">
        <x-slot:meta>
            <x-badge :tone="$site->status === 'active' ? 'success' : 'warning'">{{ ucfirst(str_replace('_', ' ', $site->status)) }}</x-badge>
            <span class="font-mono text-xs">{{ $site->slug }}</span>
            <span>{{ $site->user->email ?? 'No owner' }}</span>
        </x-slot:meta>
        <x-slot:actions>
            @if ($ownAccess || $grant)
                <x-button :href="route('sites.show', $site->slug)" icon="lucide:external-link">Open site</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="grid items-start gap-6 lg:grid-cols-2">
        <x-card title="Access" data-admin-site-access="{{ $ownAccess ? 'own' : ($grant ? 'allowed' : 'none') }}">
            @if ($ownAccess)
                <p class="text-sm text-fg-muted">You're a member of this site, so you can open it as usual.</p>
            @elseif ($grant)
                <p class="text-sm text-fg">The customer allows access until <strong class="font-medium">{{ $grant->expires_at->format('j M Y, H:i T') }}</strong>.
                </p>
                @if ($grant->note)
                    <p class="mt-2 text-sm text-fg-muted">They wrote: {{ $grant->note }}</p>
                @endif
                <p class="mt-2 text-sm text-fg-muted">Everything you open or change is listed on the site for the customer to see.</p>
            @else
                <p class="text-sm text-fg-muted">You can't open this site. If the customer has asked for help, ask them to allow it under Settings, Access,
                    Support access,
                    or send them this address:</p>
                <p class="mt-2 font-mono text-xs text-fg [overflow-wrap:anywhere]">{{ route('sites.support-access', $site->slug) }}</p>
            @endif
        </x-card>

        <x-card title="Health">
            <ul class="space-y-3 text-sm">
                @forelse ($site->environments as $env)
                    <li>
                        <p class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-medium text-fg">{{ $env->name }}</span>
                            <x-badge :tone="$env->status === 'failed' || $env->health_ok === false ? 'danger' : 'neutral'">{{ ucfirst(str_replace('_', ' ', $env->status)) }}</x-badge>
                        </p>
                        <p class="text-xs text-fg-muted">
                            {{ $env->health_message ?: ($env->last_health_check_at ? 'Checked ' . $env->last_health_check_at->diffForHumans() : 'No health check yet') }}
                        </p>
                    </li>
                @empty
                    <li class="text-fg-muted">No environments.</li>
                @endforelse
            </ul>
        </x-card>

        @if ($podHosting->isNotEmpty())
            @include('sites._pod_hosting', ['podHosting' => $podHosting])
        @endif

        <x-card title="Delete site" tone="danger">
            <p class="text-sm text-fg-muted">Removes the site and everything it holds. You confirm on the next page.</p>
            <x-button class="mt-3" variant="secondary" size="sm" icon="lucide:trash-2" :href="route('admin.sites.confirm-delete', $site)">Delete site…</x-button>
        </x-card>
    </div>
</x-app-layout>
