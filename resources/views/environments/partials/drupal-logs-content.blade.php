{{-- Inner content shared by /drupal-logs page (full) and the env-show modal. --}}
<div class="space-y-4">
    <p class="text-xs text-gray-500">Most recent 50 entries from <code>drush watchdog:show</code> on {{ $env->name }}.</p>

    @if($result['success'])
        @if(trim($result['output']) === '')
        <p class="text-sm text-gray-500 italic">No log entries.</p>
        @else
        <pre class="bg-gray-950 text-gray-100 text-xs p-4 rounded-lg overflow-x-auto whitespace-pre-wrap max-h-[60vh]">{{ $result['output'] }}</pre>
        @endif
    @else
    <div class="bg-red-50 border border-red-200 rounded-lg p-4 text-sm text-red-800">
        <p class="font-medium mb-1">Could not read logs (exit code {{ $result['exit_code'] ?? '?' }}).</p>
        <pre class="text-xs whitespace-pre-wrap">{{ $result['output'] }}</pre>
    </div>
    @endif
</div>
