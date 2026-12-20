@php
    $running = collect($states)->filter(fn($state) => $state === 'running')->count();
    if (!$worker->enabled) {
        [$tone, $label] = ['neutral', 'Disabled'];
    } elseif ($worker->isSchedule()) {
        [$tone, $label] = match ($worker->last_run_ok) {
            true => ['success', 'Last run OK'],
            false => ['danger', 'Last run failed'],
            default => ['neutral', 'Not run yet'],
        };
    } elseif ($env->status !== 'active') {
        [$tone, $label] = ['neutral', 'Starts with ' . $env->name];
    } elseif ($running === $worker->processes) {
        [$tone, $label] = ['success', $worker->processes === 1 ? 'Running' : "{$running} running"];
    } elseif ($running > 0) {
        [$tone, $label] = ['warning', "{$running} of {$worker->processes} running"];
    } else {
        [$tone, $label] = ['warning', 'Starting'];
    }
    $nextRun = $worker->enabled ? $worker->nextRunAt() : null;
@endphp
<li data-worker-row="{{ $worker->id }}">
    <details class="group" @if (old('form_id') === 'worker-' . $worker->id) open @endif>
        <summary class="flex cursor-pointer list-none flex-col gap-3 px-4 py-3 hover:bg-subtle/70 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold text-fg">{{ $worker->name }}</span>
                    <x-badge tone="neutral">{{ $worker->typeLabel() }}</x-badge>
                </div>
                <code class="mt-1 block truncate font-mono text-xs text-fg-muted">
                    @if ($worker->isSchedule())
                        <span class="text-accent-fg">{{ $worker->schedule }}</span>
                    @endif
                    {{ $worker->commandLine() }}
                </code>
                <p class="mt-1 text-xs text-fg-muted">
                    @if ($worker->isSchedule())
                        @if ($nextRun)
                            Next run {{ $nextRun->format('j M, H:i') }} UTC
                        @endif
                        @if ($worker->last_run_at)
                            · Last ran {{ $worker->last_run_at->diffForHumans() }}
                        @endif
                    @else
                        {{ $worker->processes }} {{ Str::plural('process', $worker->processes) }} · restarts {{ $worker->sleep }}s after it stops
                    @endif
                </p>
            </div>
            <div class="flex shrink-0 items-center gap-3">
                <span class="flex items-center gap-1.5 text-xs font-medium text-fg-muted" data-worker-status>
                    <x-status-dot :tone="$tone" size="sm" :pulse="false" /> {{ $label }}
                </span>
                <span class="text-xs font-semibold text-accent-fg group-open:hidden">{{ $canEdit ? 'Edit' : 'Details' }}</span>
                <iconify-icon icon="lucide:chevron-up" class="hidden text-base text-fg-subtle group-open:block"></iconify-icon>
            </div>
        </summary>
        <div class="space-y-4 border-t border-line bg-subtle/40 px-4 py-4">
            @if ($worker->isSchedule() && $worker->last_run_output)
                <div>
                    <p class="mb-1.5 text-sm font-medium text-fg-muted">Output of the last run</p>
                    <pre class="max-h-48 overflow-auto rounded-lg bg-slate-900 px-4 py-3 font-mono text-xs leading-5 text-slate-100">{{ $worker->last_run_output }}</pre>
                </div>
            @endif
            @include('environments.partials.worker-form', ['worker' => $worker])
            @if ($canEdit)
                <form method="POST" action="{{ route('environments.workers.destroy', [$site->slug, $env->slug, $worker->id]) }}" class="flex justify-end">
                    @csrf
                    @method('DELETE')
                    <x-button variant="ghost" size="sm" icon="lucide:trash-2" class="!text-danger-fg hover:!bg-danger-soft"
                        data-confirm="Remove {{ $worker->name }}? Its processes stop straight away.">Remove</x-button>
                </form>
            @endif
        </div>
    </details>
</li>
