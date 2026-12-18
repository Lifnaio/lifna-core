<x-app-layout :title="'Deployment #' . $deployment->id">
    <div class="max-w-4xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-slate-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-slate-900">{{ $site->name }}</a>
            <span>›</span>
            <a href="{{ route('deployments.index', $site->slug) }}" class="hover:text-slate-900">Deployments</a>
            <span>›</span>
            <span>#{{ $deployment->id }}</span>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-6">
            <div class="flex items-start justify-between mb-6">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">Deployment #{{ $deployment->id }}</h1>
                    <p class="text-sm text-slate-500 mt-1">
                        {{ $deployment->environment->name ?? '—' }} · branch <code
                            class="bg-slate-100 px-1.5 py-0.5 rounded text-xs">{{ $deployment->branch }}</code>
                        @if ($deployment->triggeredBy)
                            · by {{ $deployment->triggeredBy->name }}
                        @endif
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    @can('update', $site)
                        @if ($pilotLink = app(\App\Services\PilotApi\PilotLinks::class)->fixDeployment($deployment))
                            <x-button variant="secondary" icon="lucide:sparkles" :href="$pilotLink" target="_blank" rel="noopener">Fix with Pilot</x-button>
                        @endif
                    @endcan
                    <span
                        class="inline-flex items-center px-3 py-1 rounded-full text-sm font-semibold
                    {{ $deployment->status === 'success' ? 'bg-green-100 text-green-800' : '' }}
                    {{ $deployment->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                    {{ $deployment->status === 'running' ? 'bg-blue-100 text-blue-800' : '' }}
                    {{ $deployment->status === 'pending' ? 'bg-slate-100 text-slate-800' : '' }}
                ">{{ ucfirst($deployment->status) }}</span>
                </div>
            </div>

            <dl class="grid grid-cols-2 sm:grid-cols-4 gap-4 mb-6 p-4 bg-slate-50 rounded-lg text-sm">
                <div>
                    <dt class="text-slate-500 text-xs">Started</dt>
                    <dd class="font-medium text-slate-900 mt-0.5">{{ $deployment->started_at?->format('d M Y H:i:s') ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500 text-xs">Finished</dt>
                    <dd class="font-medium text-slate-900 mt-0.5">{{ $deployment->finished_at?->format('d M Y H:i:s') ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500 text-xs">Duration</dt>
                    <dd class="font-medium text-slate-900 mt-0.5">{{ $deployment->duration_formatted ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500 text-xs">Trigger</dt>
                    <dd class="font-medium text-slate-900 mt-0.5">{{ ucfirst(str_replace('_', ' ', $deployment->trigger)) }}</dd>
                </div>
            </dl>

            @if ($deployment->steps)
                <div class="mb-6">
                    <h2 class="text-sm font-semibold text-slate-900 mb-3">Steps</h2>
                    <div class="space-y-2">
                        @foreach ($deployment->steps as $step)
                            <div class="flex items-center gap-3 text-sm">
                                <span
                                    class="{{ $step['status'] === 'ok' ? 'text-green-600' : ($step['status'] === 'failed' ? 'text-red-600' : 'text-yellow-600') }}">
                                    {{ $step['status'] === 'ok' ? '✓' : ($step['status'] === 'failed' ? '✗' : '⚠') }}
                                </span>
                                <span class="font-medium text-slate-700">{{ str_replace('_', ' ', $step['step']) }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($deployment->log)
                <div>
                    <h2 class="text-sm font-semibold text-slate-900 mb-3">Deployment log</h2>
                    <pre class="bg-slate-900 text-green-400 text-xs rounded-lg p-4 overflow-x-auto whitespace-pre-wrap font-mono leading-5 max-h-96 overflow-y-auto">{{ $deployment->log }}</pre>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
