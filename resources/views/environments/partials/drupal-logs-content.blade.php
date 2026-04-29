{{-- Inner content shared by /drupal-logs page (full) and the env-show modal. --}}
<div class="space-y-4">
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs text-slate-500">Most recent 50 entries from <code class="bg-slate-100 px-1 rounded font-mono">drush watchdog:show</code> on <strong class="text-slate-700">{{ $env->name }}</strong>.</p>
        <x-badge :tone="$result['success'] ? 'success' : 'danger'">
            {{ $result['success'] ? 'OK' : ('exit ' . ($result['exit_code'] ?? '?')) }}
        </x-badge>
    </div>

    @if($result['success'])
        @if(trim($result['output']) === '')
        <x-empty-state icon="lucide:file-text" title="No log entries"
                       description="Drupal hasn't recorded any events on this environment recently." />
        @else
        <x-code-log-viewer :log="$result['output']"
                           filename="drupal-logs-{{ $env->slug }}.txt"
                           maxHeight="max-h-[60vh]"
                           :highlightFirstError="true" />
        @endif
    @else
    <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-900">
        <p class="font-medium mb-2 flex items-center gap-1.5">
            <iconify-icon icon="lucide:alert-triangle" class="text-base"></iconify-icon>
            Could not read logs (exit code {{ $result['exit_code'] ?? '?' }})
        </p>
        <x-code-log-viewer :log="$result['output'] ?: 'No output.'"
                           filename="drupal-logs-error.txt"
                           maxHeight="max-h-64" :highlightFirstError="true" />
    </div>
    @endif
</div>
