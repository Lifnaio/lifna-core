@php
    /** @var \App\Models\Action $action */
    /** @var \Illuminate\Support\Collection $runs */
    $tone = $action->tone;
    $runCount = $runs->count();
    $metadata = $action->metadata ?? [];
    $branch = is_string($metadata['branch'] ?? null) ? $metadata['branch'] : null;
    $commitHash = is_string($metadata['commit_hash'] ?? null) ? $metadata['commit_hash'] : null;
    $commitUrl = is_string($metadata['commit_url'] ?? null) ? $metadata['commit_url'] : null;
    $commitSubject = $action->commit_subject;
    $detail = $action->activity_detail;
    $deploymentStatus = $action->type === 'code_push' ? $metadata['deployment_status'] ?? null : null;
    [$deployLabel, $deployTone] = match ($deploymentStatus) {
        'queued' => ['Not deployed', 'warning'],
        'deploying' => ['Deploying', 'info'],
        'deployed' => ['Deployed', 'success'],
        'failed' => ['Deploy failed', 'danger'],
        'superseded' => ['Replaced by a newer deploy', 'neutral'],
        default => [null, null],
    };
    // The mockup's row: what happened, one line of detail, then a status word and when, so the list scans like a log.
    [$statusLabel, $statusTone] = $deployLabel
        ? [null, null]
        : match ($action->status) {
            'success' => [$action->type === 'deploy' ? 'Succeeded' : 'Done', 'success'],
            'failed' => ['Failed', 'danger'],
            'cancelled' => ['Cancelled', 'neutral'],
            'pending' => ['Waiting', 'neutral'],
            'running' => ['In progress', 'info'],
            default => [null, null],
        };
    $canRetry =
        $tone === 'failed' &&
        in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision'], true) &&
        Gate::allows($action->type === 'deploy' ? 'deploy' : 'update', $site);
    $linkCls = 'inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-accent/30';
@endphp
<div class="flex gap-3 py-3" data-activity-row data-activity-type="{{ $action->type }}">
    <x-activity-icon :action="$action" size="h-8 w-8 text-base" />
    <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <p class="text-sm font-semibold {{ $tone === 'failed' ? 'text-danger-fg' : 'text-fg' }}">{{ $action->activity_title }}</p>
            @if ($runCount > 1)
                <x-badge tone="neutral">{{ $runCount }} runs</x-badge>
            @endif
            @if ($deployLabel)
                <x-badge :tone="$deployTone">{{ $deployLabel }}</x-badge>
            @endif
        </div>

        @if ($commitSubject || $commitHash)
            <p class="mt-0.5 flex min-w-0 items-center gap-2 text-xs text-fg-muted">
                @if ($commitHash)
                    @if ($commitUrl)
                        <a href="{{ $commitUrl }}" target="_blank" rel="noopener"
                            class="flex-shrink-0 rounded bg-subtle px-1.5 py-0.5 font-mono text-xs text-fg-muted hover:bg-subtle-active hover:text-fg">{{ substr($commitHash, 0, 7) }}</a>
                    @else
                        <code class="flex-shrink-0 rounded bg-subtle px-1.5 py-0.5 font-mono text-xs text-fg-muted">{{ substr($commitHash, 0, 7) }}</code>
                    @endif
                @endif
                @if ($commitSubject)
                    <span class="truncate"
                        title="{{ $action->type === 'code_push' ? $action->message : $metadata['commit_message'] ?? $commitSubject }}">{{ $commitSubject }}</span>
                @endif
            </p>
        @endif

        @if ($detail)
            <p class="mt-0.5 line-clamp-2 text-xs {{ $tone === 'failed' ? 'text-danger-fg' : 'text-fg-muted' }}">{{ $detail }}</p>
        @endif

        <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-fg-subtle">
            @if ($runCount > 1)
                <span title="{{ $runs->last()->created_at->toDayDateTimeString() }} – {{ $action->created_at->toDayDateTimeString() }}">
                    Since {{ $runs->last()->created_at->diffForHumans() }}
                </span>
            @endif
            @if ($branch)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:git-branch" class="text-xs"></iconify-icon>{{ $branch }}</span>
            @endif
            @if ($runCount === 1 && $action->duration_label)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:timer"
                        class="text-xs"></iconify-icon>{{ $action->duration_label }}</span>
            @endif
            @if ($action->user)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:user" class="text-xs"></iconify-icon>{{ $action->user->name }}</span>
            @endif
        </div>

        @if ($runCount > 1)
            <details class="group mt-2">
                <summary class="inline-flex cursor-pointer list-none items-center gap-1 text-xs font-semibold text-fg-muted hover:text-fg">
                    <iconify-icon icon="lucide:chevron-right" class="text-xs transition-transform group-open:rotate-90"></iconify-icon>
                    Show all {{ $runCount }} runs
                </summary>
                <ul class="mt-2 divide-y divide-line rounded-card border border-line bg-subtle text-xs">
                    @foreach ($runs as $run)
                        <li class="flex items-center justify-between gap-3 px-3 py-1.5">
                            <span class="text-fg-muted" title="{{ $run->created_at->toDayDateTimeString() }}">
                                {{ $run->created_at->diffForHumans() }}@if ($run->duration_label)
                                    · {{ $run->duration_label }}
                                @endif
                            </span>
                            <a href="{{ route('actions.show', [$site->slug, $run->id]) }}" class="font-semibold text-fg-muted hover:text-fg">Logs</a>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>
    <div class="flex flex-shrink-0 flex-col items-end gap-1">
        <div class="flex items-center gap-2">
            @if ($statusLabel)
                <x-badge :tone="$statusTone">{{ $statusLabel }}</x-badge>
            @endif
            <span class="whitespace-nowrap text-xs text-fg-muted"
                title="{{ $action->created_at->toDayDateTimeString() }}">{{ $action->created_at->diffForHumans() }}</span>
        </div>
        <div class="flex items-center gap-1">
            @if ($commitUrl && $action->type === 'code_push')
                <a href="{{ $commitUrl }}" target="_blank" rel="noopener" class="{{ $linkCls }} text-fg-muted hover:bg-subtle hover:text-fg">
                    <iconify-icon icon="lucide:file-diff" class="text-sm"></iconify-icon>
                    Diff
                </a>
            @endif
            <a href="{{ route('actions.show', [$site->slug, $action->id]) }}"
                class="{{ $linkCls }} {{ $tone === 'failed' ? 'text-danger-fg hover:bg-danger-soft hover:text-danger-fg' : 'text-fg-muted hover:bg-subtle hover:text-fg' }}">
                <iconify-icon icon="lucide:file-text" class="text-sm"></iconify-icon>
                {{ $tone === 'failed' ? 'View technical log' : 'Logs' }}
            </a>
            @if ($canRetry)
                <form method="POST" action="{{ route('actions.retry', [$site->slug, $action->id]) }}">
                    @csrf
                    <button type="submit" class="{{ $linkCls }} text-accent-fg hover:bg-accent-soft hover:text-accent-fg">
                        <iconify-icon icon="lucide:rotate-cw" class="text-sm"></iconify-icon>
                        Retry
                    </button>
                </form>
            @endif
        </div>
    </div>
</div>
