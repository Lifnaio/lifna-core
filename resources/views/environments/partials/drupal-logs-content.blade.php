{{-- Inner content shared by /drupal-logs page (full) and the env-show modal. --}}
<div class="space-y-4">
    <div class="flex items-center justify-between gap-3 flex-wrap">
        <p class="text-xs text-fg-muted">Most recent 50 entries from <code class="bg-subtle px-1 rounded font-mono">drush watchdog:show</code> on <strong
                class="text-fg-muted">{{ $env->name }}</strong>, grouped by matching type, severity, and message.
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
        <x-alert tone="warning" :live="false" title="Drupal installer is pending">
            <p>Complete the browser installer for {{ $env->name }} before reading watchdog logs.</p>
            @if ($env->url)
                <a href="{{ route('environments.open', [$site->slug, $env->slug]) }}" target="_blank" rel="noopener"
                    class="mt-3 inline-flex items-center gap-1 font-semibold text-accent-fg hover:underline">
                    Open installer
                    <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
                </a>
            @endif
        </x-alert>
    @elseif ($result['success'])
        @if (trim($result['output']) === '')
            <x-empty-state icon="lucide:file-text" title="No log entries" description="Drupal hasn't recorded any events on this environment recently." />
        @elseif (empty($groups))
            <x-lifna::log-viewer :log="$result['output']" source="drupal-logs-{{ $env->slug }}.txt" maxHeight="max-h-[60vh]" highlight="first-error" />
        @else
            <x-lifna::table caption="Drupal log entries on {{ $env->name }}" data-log-groups>
                <thead class="border-b border-line text-left text-xs text-fg-muted">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 font-medium">Message</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Severity</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Type</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Times</th>
                        <th scope="col" class="px-4 py-2.5 font-medium">Latest</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($groups as $group)
                        @php
                            $severityTone = match (strtolower($group['severity'])) {
                                'emergency', 'alert', 'critical', 'error' => 'danger',
                                'warning' => 'warning',
                                default => 'neutral',
                            };
                        @endphp
                        <tr class="align-top">
                            <td data-primary class="px-4 py-3 text-sm text-fg [overflow-wrap:anywhere]">{{ $group['message'] }}</td>
                            <td data-label="Severity" class="px-4 py-3"><x-lifna::badge :tone="$severityTone">{{ $group['severity'] }}</x-lifna::badge></td>
                            <td data-label="Type" class="px-4 py-3 font-mono text-xs text-fg-muted">{{ $group['type'] }}</td>
                            <td data-label="Times" class="px-4 py-3"><span class="font-mono text-xs">{{ $group['count'] }}</span></td>
                            <td data-label="Latest" class="whitespace-nowrap px-4 py-3">
                                <div>
                                    {{ $group['latest_date'] }}
                                    <span class="block text-xs text-fg-muted">#{{ $group['latest_id'] }}@if ($group['first_id'] !== $group['latest_id'])
                                            , first #{{ $group['first_id'] }}
                                        @endif
                                    </span>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-lifna::table>

            <details class="rounded-card border border-line bg-surface">
                <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-fg">Raw Drush output</summary>
                <div class="border-t border-line bg-surface p-3">
                    <x-lifna::log-viewer :log="$result['output']" source="drupal-logs-{{ $env->slug }}.txt" maxHeight="max-h-72" highlight="first-error" />
                </div>
            </details>
        @endif
    @else
        <x-lifna::alert tone="danger" :live="false" title="Could not read logs (exit code {{ $result['exit_code'] ?? '?' }})" class="mb-3">What the
            command said is below.</x-lifna::alert>
        <x-lifna::log-viewer :log="$result['output'] ?: 'No output.'" source="drupal-logs-error.txt" maxHeight="max-h-64" highlight="first-error" />
    @endif
</div>
