@php
    $latest = $deployments->first();
@endphp
<div class="space-y-4">
    <p class="text-xs text-fg-muted">{{ \App\Services\EnvironmentLogService::SOURCES['deploy']['description'] }}</p>

    @if (!$latest)
        <x-empty-state icon="lucide:rocket" title="No deploys yet" description="Deploy logs appear here after the first deploy to {{ $env->name }}." />
    @else
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <div class="min-w-0">
                <p class="font-medium text-fg">{{ $latest->branch }}@if ($latest->commit_hash)
                        <span class="font-mono text-xs text-fg-muted">{{ substr($latest->commit_hash, 0, 7) }}</span>
                    @endif
                </p>
                <p class="text-xs text-fg-muted">
                    {{ $latest->commit_message ? Str::limit($latest->commit_message, 90) . ' · ' : '' }}{{ $latest->created_at?->diffForHumans() }}</p>
            </div>
            <x-badge :tone="match ($latest->status) {
                'success' => 'success',
                'failed' => 'danger',
                'queued', 'running' => 'warning',
                default => 'neutral',
            }">{{ ucfirst($latest->status) }}</x-badge>
        </div>

        <x-lifna::log-viewer :log="(string) $latest->log" source="deploy-{{ $env->slug }}-{{ $latest->id }}.log" maxHeight="max-h-[60vh]" :highlight="($latest->status === 'failed') ? 'first-error' : 'none'"
            emptyMessage="This deploy didn't record a log." />

        @if ($deployments->count() > 1)
            <div>
                <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-fg-muted">Earlier deploys</h3>
                <ul class="divide-y divide-line rounded-card border border-line">
                    @foreach ($deployments->skip(1) as $deployment)
                        <li>
                            <a href="{{ route('deployments.show', [$site->slug, $deployment]) }}"
                                class="flex items-center justify-between gap-2 px-4 py-2.5 text-sm hover:bg-subtle">
                                <span class="min-w-0 truncate text-fg-muted">{{ $deployment->branch }}
                                    @if ($deployment->commit_hash)
                                        <span class="font-mono text-xs text-fg-muted">{{ substr($deployment->commit_hash, 0, 7) }}</span>
                                    @endif
                                    <span class="text-xs text-fg-subtle">· {{ $deployment->created_at?->diffForHumans() }}</span>
                                </span>
                                <span class="text-xs text-fg-muted">{{ ucfirst($deployment->status) }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endif
</div>
