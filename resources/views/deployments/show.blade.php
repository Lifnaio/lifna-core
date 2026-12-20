<x-app-layout :title="'Deployment #' . $deployment->id">
    <div class="max-w-4xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-fg-muted">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-fg">{{ $site->name }}</a>
            <span>›</span>
            <a href="{{ route('deployments.index', $site->slug) }}" class="hover:text-fg">Deployments</a>
            <span>›</span>
            <span>#{{ $deployment->id }}</span>
        </div>

        <div class="bg-surface rounded-xl border border-line p-6">
            <div class="flex items-start justify-between mb-6">
                <div>
                    <h1 class="text-xl font-bold text-fg">Deployment #{{ $deployment->id }}</h1>
                    <p class="text-sm text-fg-muted mt-1">
                        {{ $deployment->environment->name ?? '—' }} · branch <code
                            class="bg-subtle px-1.5 py-0.5 rounded text-xs">{{ $deployment->branch }}</code>
                        @if ($deployment->triggeredBy)
                            · by {{ $deployment->triggeredBy->name }}
                        @endif
                    </p>
                </div>
                <span
                    class="inline-flex items-center px-3 py-1 rounded-full text-sm font-semibold
                    {{ $deployment->status === 'success' ? 'bg-success-soft text-success-fg' : '' }}
                    {{ $deployment->status === 'failed' ? 'bg-danger-soft text-danger-fg' : '' }}
                    {{ $deployment->status === 'running' ? 'bg-info-soft text-info-fg' : '' }}
                    {{ $deployment->status === 'pending' ? 'bg-subtle text-fg' : '' }}
                ">{{ ucfirst($deployment->status) }}</span>
            </div>

            <dl class="grid grid-cols-2 sm:grid-cols-4 gap-4 mb-6 p-4 bg-subtle rounded-lg text-sm">
                <div>
                    <dt class="text-fg-muted text-xs">Started</dt>
                    <dd class="font-medium text-fg mt-0.5">{{ $deployment->started_at?->format('d M Y H:i:s') ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-fg-muted text-xs">Finished</dt>
                    <dd class="font-medium text-fg mt-0.5">{{ $deployment->finished_at?->format('d M Y H:i:s') ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-fg-muted text-xs">Duration</dt>
                    <dd class="font-medium text-fg mt-0.5">{{ $deployment->duration_formatted ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-fg-muted text-xs">Trigger</dt>
                    <dd class="font-medium text-fg mt-0.5">{{ ucfirst(str_replace('_', ' ', $deployment->trigger)) }}</dd>
                </div>
            </dl>

            @if ($deployment->steps)
                <div class="mb-6">
                    <h2 class="text-sm font-semibold text-fg mb-3">Steps</h2>
                    <div class="space-y-2">
                        @foreach ($deployment->steps as $step)
                            <div class="flex items-center gap-3 text-sm">
                                <span
                                    class="{{ $step['status'] === 'ok' ? 'text-success-fg' : ($step['status'] === 'failed' ? 'text-danger-fg' : 'text-warning-fg') }}">
                                    {{ $step['status'] === 'ok' ? '✓' : ($step['status'] === 'failed' ? '✗' : '⚠') }}
                                </span>
                                <span class="font-medium text-fg-muted">{{ str_replace('_', ' ', $step['step']) }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($deployment->log)
                <div>
                    <h2 class="text-sm font-semibold text-fg mb-3">Deployment log</h2>
                    <pre class="bg-slate-900 text-success text-xs rounded-lg p-4 overflow-x-auto whitespace-pre-wrap font-mono leading-5 max-h-96 overflow-y-auto">{{ $deployment->log }}</pre>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
