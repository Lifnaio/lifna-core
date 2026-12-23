@props(['action'])
@php
    $tone = $action->tone;
    $border = match ($tone) {
        'success' => 'border-l-success',
        'failed' => 'border-l-danger',
        'running' => 'border-l-accent',
        'warning' => 'border-l-warning',
        default => 'border-l-line',
    };
    $bg = match ($tone) {
        'failed' => 'bg-danger-soft/60',
        'running' => 'bg-accent-soft/40',
        default => 'bg-surface',
    };
    $titleCls = $tone === 'failed' ? 'text-danger-fg' : 'text-fg';
    $stepText = $tone === 'running' && $action->message ? $action->message : null;
    $bodyText = !$stepText && $action->message && $action->message !== $action->activity_title ? $action->message : null;
    $metadata = $action->metadata ?? [];
    $deploymentStatus = $action->type === 'code_push' ? $metadata['deployment_status'] ?? null : null;
    $deploymentStatusLabel = match ($deploymentStatus) {
        'queued' => 'Not deployed',
        'deploying' => 'Deploying',
        'deployed' => 'Deployed',
        'failed' => 'Deploy failed',
        'superseded' => 'Superseded',
        default => null,
    };
    $deploymentStatusTone = match ($deploymentStatus) {
        'deployed' => 'success',
        'failed' => 'danger',
        'queued', 'deploying', 'superseded' => 'warning',
        default => 'neutral',
    };
    $commitHash = is_string($metadata['commit_hash'] ?? null) ? $metadata['commit_hash'] : null;
    $commitUrl = is_string($metadata['commit_url'] ?? null) ? $metadata['commit_url'] : null;
@endphp
<div class="flex items-start gap-3 px-5 py-3.5 border-l-[3px] {{ $border }} {{ $bg }}">
    <x-activity-icon :action="$action" class="mt-0.5" />
    <div class="flex-1 min-w-0">
        <div class="flex items-center gap-2 flex-wrap">
            <p class="text-sm font-semibold {{ $titleCls }} truncate">{{ $action->activity_title }}</p>
            <x-badge tone="neutral">{{ $action->type_label }}</x-badge>
            @if ($deploymentStatusLabel)
                <x-badge :tone="$deploymentStatusTone">{{ $deploymentStatusLabel }}</x-badge>
            @endif
        </div>
        @if ($stepText)
            <p class="text-xs text-accent-fg mt-1 font-medium flex items-center gap-1">
                <iconify-icon icon="lucide:chevron-right" class="text-xs"></iconify-icon>
                {{ $stepText }}
            </p>
        @elseif($bodyText)
            <p class="text-xs text-fg-muted mt-0.5 line-clamp-2">{{ $bodyText }}</p>
        @endif
        {{-- Progress bar deliberately omitted: live progress is shown in the
             prominent live-action-strip at the top of the page. Re-rendering
             a per-row bar here would either duplicate or, without per-row
             AJAX polling, drift out of sync. --}}
        <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-fg-muted">
            @if ($commitHash && $commitUrl)
                <a href="{{ $commitUrl }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 font-medium text-fg-muted hover:text-fg">
                    <iconify-icon icon="lucide:github" class="text-xs"></iconify-icon>{{ substr($commitHash, 0, 7) }}
                </a>
            @endif
            @if ($action->environment)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:git-branch"
                        class="text-xs"></iconify-icon>{{ $action->environment->name }}</span>
            @endif
            @if ($action->user)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:user" class="text-xs"></iconify-icon>{{ $action->user->name }}</span>
            @endif
            @if ($action->duration_label)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:timer"
                        class="text-xs"></iconify-icon>{{ $action->duration_label }}</span>
            @endif
            <span title="{{ $action->created_at->toDayDateTimeString() }}">{{ $action->created_at->diffForHumans() }}</span>
        </div>
    </div>
    <div class="flex items-center gap-1 flex-shrink-0">
        <a href="{{ route('actions.show', [$action->site->slug, $action->id]) }}"
            class="text-xs font-medium {{ $tone === 'failed' ? 'text-danger-fg hover:text-danger-fg border border-danger-line hover:border-danger-line px-2.5 py-1 rounded-md focus:outline-none focus:ring-2 focus:ring-danger/30' : 'text-fg-muted hover:text-fg px-2.5 py-1 focus:outline-none focus:ring-2 focus:ring-accent/30 rounded-md' }}">
            View logs
        </a>
        @if (
            $tone === 'failed' &&
                in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision'], true) &&
                Gate::allows($action->type === 'deploy' ? 'deploy' : 'update', $action->site))
            <form method="POST" action="{{ route('actions.retry', [$action->site->slug, $action->id]) }}">
                @csrf
                <button type="submit"
                    class="inline-flex items-center gap-1 text-xs font-medium text-accent-fg hover:text-accent-fg px-2.5 py-1 rounded-md focus:outline-none focus:ring-2 focus:ring-accent/30">
                    <iconify-icon icon="lucide:rotate-cw" class="text-xs"></iconify-icon> Retry
                </button>
            </form>
        @endif
    </div>
</div>
