<x-app-layout title="Deployments" :currentSite="$site">
    <x-page-header title="Deployments" icon="lucide:rocket" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Deployments']]" />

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
            <div class="divide-y divide-slate-100">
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
                            'success' => 'border-l-emerald-500',
                            'danger' => 'border-l-red-500',
                            'info' => 'border-l-purple-700',
                            'warning' => 'border-l-amber-500',
                            default => 'border-l-slate-300',
                        };
                    @endphp
                    <div
                        class="grid gap-4 px-5 py-4 border-l-4 {{ $accent }} hover:bg-slate-50 sm:grid-cols-[7rem_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-center">
                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Deployment</p>
                            <div class="mt-1 flex items-center gap-2">
                                <span class="font-mono text-sm text-slate-500">#{{ $d->id }}</span>
                                <x-badge :tone="$tone" :pulse="in_array($d->status, ['running', 'pending'])">{{ ucfirst($d->status) }}</x-badge>
                            </div>
                        </div>

                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Environment</p>
                            <p class="mt-1 truncate text-sm font-semibold text-slate-900">{{ $d->environment->name ?? '—' }}</p>
                        </div>

                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Branch</p>
                            <code
                                class="mt-1 inline-flex max-w-full rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">{{ $d->branch }}</code>
                        </div>

                        <div class="min-w-0">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Started</p>
                            <p class="mt-1 truncate text-sm text-slate-600">
                                {{ $d->created_at->diffForHumans() }}
                                @if ($d->duration_formatted)
                                    · {{ $d->duration_formatted }}
                                @endif
                            </p>
                            <p class="mt-0.5 truncate text-xs text-slate-500">
                                {{ $d->triggeredBy?->name ?? 'System' }}
                                @if ($d->trigger)
                                    · {{ ucfirst($d->trigger) }} trigger
                                @endif
                            </p>
                        </div>

                        <a href="{{ route('deployments.show', [$site->slug, $d->id]) }}"
                            class="inline-flex items-center justify-start gap-1 text-sm font-medium text-purple-700 hover:text-purple-900 sm:justify-end whitespace-nowrap">View
                            logs →</a>
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>
    <div class="mt-4">{{ $deployments->links() }}</div>
</x-app-layout>
