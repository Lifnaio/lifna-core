{{-- Inner content shared by /drupal-logs page (full) and the env-show modal. --}}
<div class="space-y-4">
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs text-slate-500">Most recent 50 entries from <code class="bg-slate-100 px-1 rounded font-mono">drush watchdog:show</code> on <strong
                class="text-slate-700">{{ $env->name }}</strong>, grouped by matching type, severity, and message.
            @if ($result['success'] && !empty($groups))
                Showing {{ count($groups) }} grouped {{ Str::plural('row', count($groups)) }} from {{ count($entries) }} parsed
                {{ Str::plural('entry', count($entries)) }}.
            @endif
        </p>
        <x-badge :tone="$installPending ?? false ? 'warning' : ($result['success'] ? 'success' : 'danger')">
            {{ $installPending ?? false ? 'Install pending' : ($result['success'] ? 'OK' : 'exit ' . ($result['exit_code'] ?? '?')) }}
        </x-badge>
    </div>

    @if ($installPending ?? false)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p class="mb-2 flex items-center gap-1.5 font-medium">
                <iconify-icon icon="lucide:circle-alert" class="text-base"></iconify-icon>
                Drupal installer is pending
            </p>
            <p>Complete the browser installer for {{ $env->name }} before reading watchdog logs.</p>
            @if ($env->url)
                <a href="{{ route('environments.open', [$site->slug, $env->slug]) }}" target="_blank" rel="noopener"
                    class="mt-3 inline-flex items-center gap-1 font-semibold text-amber-950 hover:underline">
                    Open installer
                    <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
                </a>
            @endif
        </div>
    @elseif ($result['success'])
        @if (trim($result['output']) === '')
            <x-empty-state icon="lucide:file-text" title="No log entries" description="Drupal hasn't recorded any events on this environment recently." />
        @elseif (empty($groups))
            <x-code-log-viewer :log="$result['output']" filename="drupal-logs-{{ $env->slug }}.txt" maxHeight="max-h-[60vh]" :highlightFirstError="true" />
        @else
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <div class="overflow-x-auto">
                    <table class="w-full table-fixed divide-y divide-slate-200 text-left text-sm">
                        <colgroup>
                            <col class="w-20">
                            <col class="w-28">
                            <col class="w-24">
                            <col class="w-24">
                            <col>
                        </colgroup>
                        <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" class="px-4 py-3">Count</th>
                                <th scope="col" class="px-4 py-3">Latest</th>
                                <th scope="col" class="px-4 py-3">Type</th>
                                <th scope="col" class="px-4 py-3">Severity</th>
                                <th scope="col" class="px-4 py-3">Message</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($groups as $group)
                                @php
                                    $severity = strtolower($group['severity']);
                                    $severityTone = match ($severity) {
                                        'emergency', 'alert', 'critical', 'error' => 'danger',
                                        'warning' => 'warning',
                                        'notice', 'info', 'debug' => 'info',
                                        default => 'neutral',
                                    };
                                @endphp
                                <tr class="align-top hover:bg-slate-50">
                                    <td class="px-4 py-3 align-top">
                                        <span
                                            class="inline-flex min-w-8 items-center justify-center rounded-full bg-slate-900 px-2 py-0.5 text-xs font-semibold text-white">{{ $group['count'] }}</span>
                                    </td>
                                    <td class="px-4 py-3 align-top text-slate-600">
                                        <div class="font-medium text-slate-900">#{{ $group['latest_id'] }}</div>
                                        <div class="text-xs text-slate-500">{{ $group['latest_date'] }}</div>
                                        @if ($group['first_id'] !== $group['latest_id'])
                                            <div class="mt-1 text-[11px] text-slate-400">first #{{ $group['first_id'] }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 align-top font-mono text-xs text-slate-700">{{ $group['type'] }}</td>
                                    <td class="px-4 py-3 align-top">
                                        <x-badge :tone="$severityTone">{{ $group['severity'] }}</x-badge>
                                    </td>
                                    <td class="px-4 py-3 align-top text-left text-slate-700">
                                        <div class="max-w-none whitespace-normal break-words text-left text-sm leading-6 [overflow-wrap:anywhere]">
                                            {{ $group['message'] }}
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <details class="rounded-xl border border-slate-200 bg-slate-50">
                <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-slate-700">Raw Drush output</summary>
                <div class="border-t border-slate-200 bg-white p-3">
                    <x-code-log-viewer :log="$result['output']" filename="drupal-logs-{{ $env->slug }}.txt" maxHeight="max-h-72" :highlightFirstError="true" />
                </div>
            </details>
        @endif
    @else
        <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-900">
            <p class="font-medium mb-2 flex items-center gap-1.5">
                <iconify-icon icon="lucide:alert-triangle" class="text-base"></iconify-icon>
                Could not read logs (exit code {{ $result['exit_code'] ?? '?' }})
            </p>
            <x-code-log-viewer :log="$result['output'] ?: 'No output.'" filename="drupal-logs-error.txt" maxHeight="max-h-64" :highlightFirstError="true" />
        </div>
    @endif
</div>
