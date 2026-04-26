<x-app-layout :title="$env->name . ' — Drupal logs'">
    <div class="max-w-5xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="hover:text-gray-900">{{ $env->name }}</a>
            <span>›</span>
            <span>Drupal logs</span>
        </div>

        <div class="flex items-center justify-between">
            <h1 class="text-2xl font-bold text-gray-900">Drupal logs (watchdog)</h1>
            <div class="flex items-center gap-2">
                <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
                   class="px-3 py-1.5 text-sm border border-gray-300 rounded-lg hover:bg-gray-50 font-medium">
                    Refresh
                </a>
                <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">
                    @csrf
                    <button type="submit" class="px-3 py-1.5 text-sm bg-purple-600 text-white rounded-lg hover:bg-purple-700 font-medium">
                        Clear cache
                    </button>
                </form>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <p class="text-xs text-gray-500 mb-3">Most recent 50 entries from <code>drush watchdog:show</code> on {{ $env->name }}.</p>
            @if($result['success'])
                @if(trim($result['output']) === '')
                <p class="text-sm text-gray-500 italic">No log entries.</p>
                @else
                <pre class="bg-gray-950 text-gray-100 text-xs p-4 rounded-lg overflow-x-auto whitespace-pre-wrap">{{ $result['output'] }}</pre>
                @endif
            @else
            <div class="bg-red-50 border border-red-200 rounded-lg p-4 text-sm text-red-800">
                <p class="font-medium mb-1">Could not read logs (exit code {{ $result['exit_code'] ?? '?' }}).</p>
                <pre class="text-xs whitespace-pre-wrap">{{ $result['output'] }}</pre>
            </div>
            @endif
        </div>
    </div>
</x-app-layout>
