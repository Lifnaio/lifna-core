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
                    <div class="flex items-center gap-4 px-5 py-3 border-l-4 {{ $accent }} hover:bg-slate-50">
                        <div class="flex-shrink-0 w-10 text-xs text-slate-400 font-mono">#{{ $d->id }}</div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="text-sm font-semibold text-slate-900">{{ $d->environment->name ?? '—' }}</span>
                                <code class="text-xs bg-slate-100 px-1.5 py-0.5 rounded font-mono text-slate-700">{{ $d->branch }}</code>
                                <x-badge :tone="$tone" :pulse="in_array($d->status, ['running', 'pending'])">{{ ucfirst($d->status) }}</x-badge>
                            </div>
                            <p class="text-xs text-slate-500 mt-0.5">
                                {{ $d->created_at->diffForHumans() }}
                                @if ($d->duration_formatted)
                                    · {{ $d->duration_formatted }}
                                @endif
                                @if ($d->triggeredBy)
                                    · {{ $d->triggeredBy->name }}
                                @endif
                                @if ($d->trigger)
                                    · trigger: {{ $d->trigger }}
                                @endif
                            </p>
                        </div>
                        <a href="{{ route('deployments.show', [$site->slug, $d->id]) }}"
                            class="text-sm font-medium text-purple-700 hover:text-purple-900 whitespace-nowrap">View logs →</a>
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>
    <div class="mt-4">{{ $deployments->links() }}</div>
</x-app-layout>
