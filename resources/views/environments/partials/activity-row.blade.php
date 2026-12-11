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
        'superseded' => ['Superseded', 'neutral'],
        default => [null, null],
    };
    $canRetry = $tone === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision'], true);
    $linkCls = 'inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-purple-500/30';
@endphp
<div class="flex gap-4 py-4" data-activity-row data-activity-type="{{ $action->type }}">
    <x-activity-icon :action="$action" size="h-10 w-10 text-lg" />
    <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
            <p class="font-semibold {{ $tone === 'failed' ? 'text-red-900' : 'text-slate-950' }}">{{ $action->activity_title }}</p>
            @if ($runCount > 1)
                <x-badge tone="neutral">{{ $runCount }} runs</x-badge>
            @endif
            @if ($deployLabel)
                <x-badge :tone="$deployTone">{{ $deployLabel }}</x-badge>
            @endif
        </div>

        @if ($commitSubject || $commitHash)
            <p class="mt-1 flex min-w-0 items-center gap-2 text-sm text-slate-600">
                @if ($commitHash)
                    @if ($commitUrl)
                        <a href="{{ $commitUrl }}" target="_blank" rel="noopener"
                            class="flex-shrink-0 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-600 hover:bg-slate-200 hover:text-slate-900">{{ substr($commitHash, 0, 7) }}</a>
                    @else
                        <code class="flex-shrink-0 rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-600">{{ substr($commitHash, 0, 7) }}</code>
                    @endif
                @endif
                @if ($commitSubject)
                    <span class="truncate"
                        title="{{ $action->type === 'code_push' ? $action->message : $metadata['commit_message'] ?? $commitSubject }}">{{ $commitSubject }}</span>
                @endif
            </p>
        @endif

        @if ($detail)
            <p class="mt-1 line-clamp-2 text-sm {{ $tone === 'failed' ? 'text-red-700' : 'text-slate-600' }}">{{ $detail }}</p>
        @endif

        <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
            @if ($runCount > 1)
                <span title="{{ $runs->last()->created_at->toDayDateTimeString() }} – {{ $action->created_at->toDayDateTimeString() }}">
                    Latest {{ $action->created_at->diffForHumans() }} · since {{ $runs->last()->created_at->diffForHumans() }}
                </span>
            @else
                <span title="{{ $action->created_at->toDayDateTimeString() }}">{{ $action->created_at->diffForHumans() }}</span>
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
                <summary class="inline-flex cursor-pointer list-none items-center gap-1 text-xs font-semibold text-slate-600 hover:text-slate-900">
                    <iconify-icon icon="lucide:chevron-right" class="text-xs transition-transform group-open:rotate-90"></iconify-icon>
                    Show all {{ $runCount }} runs
                </summary>
                <ul class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200 bg-slate-50 text-xs">
                    @foreach ($runs as $run)
                        <li class="flex items-center justify-between gap-3 px-3 py-1.5">
                            <span class="text-slate-600" title="{{ $run->created_at->toDayDateTimeString() }}">
                                {{ $run->created_at->diffForHumans() }}@if ($run->duration_label)
                                    · {{ $run->duration_label }}
                                @endif
                            </span>
                            <a href="{{ route('actions.show', [$site->slug, $run->id]) }}" class="font-semibold text-slate-600 hover:text-slate-900">Logs</a>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>
    <div class="flex flex-shrink-0 items-start gap-1">
        @if ($commitUrl && $action->type === 'code_push')
            <a href="{{ $commitUrl }}" target="_blank" rel="noopener" class="{{ $linkCls }} text-slate-600 hover:bg-slate-100 hover:text-slate-950">
                <iconify-icon icon="lucide:file-diff" class="text-sm"></iconify-icon>
                Diff
            </a>
        @endif
        <a href="{{ route('actions.show', [$site->slug, $action->id]) }}"
            class="{{ $linkCls }} {{ $tone === 'failed' ? 'text-red-700 hover:bg-red-50 hover:text-red-900' : 'text-slate-600 hover:bg-slate-100 hover:text-slate-950' }}">
            <iconify-icon icon="lucide:file-text" class="text-sm"></iconify-icon>
            {{ $tone === 'failed' ? 'View technical log' : 'Logs' }}
        </a>
        @if ($canRetry)
            <form method="POST" action="{{ route('actions.retry', [$site->slug, $action->id]) }}">
                @csrf
                <button type="submit" class="{{ $linkCls }} text-purple-700 hover:bg-purple-50 hover:text-purple-900">
                    <iconify-icon icon="lucide:rotate-cw" class="text-sm"></iconify-icon>
                    Retry
                </button>
            </form>
        @endif
    </div>
</div>
