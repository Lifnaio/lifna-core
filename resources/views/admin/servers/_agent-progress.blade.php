@php
    /** @var array{via: string, version: string|null, step: int, steps: list<string>, percent: int|null, since: int|null} $progress */
    $total = count($progress['steps']);
    $current = $progress['step'];
@endphp
<div class="mt-2 w-60 max-w-full" data-agent-progress-step="{{ $current }}">
    <div class="flex items-baseline justify-between gap-3 text-xs">
        <span class="font-medium text-slate-700">Upgrading to {{ $progress['version'] ?? 'a new release' }}</span>
        @if ($progress['since'])
            <span class="tabular-nums text-slate-400"
                data-since="{{ $progress['since'] }}">{{ \App\Services\PodAgentProgress::elapsed($progress['since']) }}</span>
        @endif
    </div>
    <div class="mt-1.5 flex gap-1" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $total }}" aria-valuenow="{{ $current }}"
        aria-valuetext="Step {{ $current + 1 }} of {{ $total }}: {{ $progress['steps'][$current] }}">
        @foreach ($progress['steps'] as $index => $label)
            <span class="relative h-1.5 flex-1 overflow-hidden rounded-full bg-slate-100" title="{{ $label }}">
                @if ($index < $current)
                    <span class="absolute inset-0 bg-purple-700"></span>
                @elseif ($index === $current)
                    @if ($progress['percent'] !== null)
                        <span class="absolute inset-y-0 left-0 bg-purple-700 transition-[width] duration-500"
                            style="width: {{ $progress['percent'] }}%"></span>
                    @else
                        <span class="absolute inset-0 animate-pulse bg-purple-300"></span>
                    @endif
                @endif
            </span>
        @endforeach
    </div>
    <p class="mt-1 text-xs text-slate-500">
        Step {{ $current + 1 }} of {{ $total }} · {{ $progress['steps'][$current] }}@if ($progress['percent'] !== null)
            <span class="tabular-nums">· {{ $progress['percent'] }}%</span>
        @endif
    </p>
</div>
