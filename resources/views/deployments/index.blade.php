<x-app-layout title="Deployments" :currentSite="$site">
    <x-page-header title="Deployments" icon="lucide:rocket" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Deployments']]" />

    @include('components.partials.environment-picker', ['environments' => $environments, 'env' => $env, 'all' => true])

    <x-card padding="p-0">
        @if ($deployments->isEmpty())
            <x-empty-state icon="lucide:rocket" title="No deployments yet"
                description="Push to a branch or click Deploy now on an environment to see deployment history here.">
                @if ($site->productionEnvironment)
                    <x-slot:action>
                        <x-button :href="route('environments.show', [$site->slug, $site->productionEnvironment->slug])" icon="lucide:rocket">Go to production</x-button>
                    </x-slot:action>
                @endif
            </x-empty-state>
        @else
            <div class="divide-y divide-line">
                @foreach ($deployments as $d)
                    @php
                        $tone = match ($d->status) {
                            'success' => 'success',
                            'failed' => 'danger',
                            'running', 'pending' => 'info',
                            'cancelled' => 'warning',
                            'queued' => 'warning',
                            default => 'neutral',
                        };
                        $accent = match ($tone) {
                            'success' => 'border-l-success',
                            'danger' => 'border-l-danger',
                            'info' => 'border-l-accent',
                            'warning' => 'border-l-warning',
                            default => 'border-l-line-control',
                        };
                    @endphp
                    <div
                        class="grid gap-4 px-5 py-4 border-l-4 {{ $accent }} hover:bg-subtle sm:grid-cols-[7rem_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-center">
                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">Deployment</p>
                            <div class="mt-1 flex items-center gap-2">
                                <span class="font-mono text-sm text-fg-muted">#{{ $d->id }}</span>
                                <x-badge :tone="$tone" :pulse="in_array($d->status, ['running', 'pending'])">{{ ucfirst($d->status) }}</x-badge>
                            </div>
                        </div>

                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">Environment</p>
                            <p class="mt-1 truncate text-sm font-semibold text-fg">{{ $d->environment->name ?? '—' }}</p>
                        </div>

                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">Branch</p>
                            <code class="mt-1 inline-flex max-w-full rounded bg-subtle px-1.5 py-0.5 font-mono text-xs text-fg-muted">{{ $d->branch }}</code>
                        </div>

                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-fg-subtle">Started</p>
                            <p class="mt-1 truncate text-sm text-fg-muted">
                                {{ $d->created_at->diffForHumans() }}
                                @if ($d->duration_formatted)
                                    · {{ $d->duration_formatted }}
                                @endif
                            </p>
                            <p class="mt-0.5 truncate text-xs text-fg-muted">
                                {{ $d->triggeredBy?->name ?? 'System' }}
                                @if ($d->trigger)
                                    · {{ ucfirst($d->trigger) }} trigger
                                @endif
                            </p>
                        </div>

                        <x-button variant="secondary" size="sm" icon="lucide:scroll-text" :href="route('deployments.show', [$site->slug, $d->id])"
                            aria-label="View log for deployment #{{ $d->id }}">View log</x-button>
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>
    <div class="mt-4">{{ $deployments->links() }}</div>
</x-app-layout>
