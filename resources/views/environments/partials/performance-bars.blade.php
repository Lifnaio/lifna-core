@php
    /** @var list<array{hour: \Carbon\CarbonImmutable, requests: int, p95_ms: ?int}> $series */
    $height ??= 'h-24';
    $peak = max(array_map(fn($point) => (int) $point['p95_ms'], $series) ?: [0]);
@endphp
<div class="{{ $height }} relative" role="img"
    aria-label="95th percentile response time per hour, peaking at {{ \App\Services\PerformanceService::formatDuration($peak ?: null) }}">
    <div class="pointer-events-none absolute inset-0 flex flex-col justify-between" aria-hidden="true">
        <div class="border-t border-dashed border-slate-100"></div>
        <div class="border-t border-dashed border-slate-100"></div>
        <div class="border-t border-slate-200"></div>
    </div>
    <div class="relative flex h-full items-end gap-[3px]">
        @foreach ($series as $point)
            @php
                $p95 = $point['p95_ms'];
                $barHeight = $p95 && $peak > 0 ? max(6, (int) round(($p95 / $peak) * 92)) : 0;
                $tone = $p95 >= 2000 ? 'bg-purple-500' : ($p95 >= 800 ? 'bg-purple-300' : 'bg-purple-200');
            @endphp
            <div class="flex h-full flex-1 items-end justify-center"
                title="{{ $point['hour']->timezone(config('app.timezone'))->format('D j M, H:00') }} · {{ $p95 === null ? 'no requests' : 'p95 ' . \App\Services\PerformanceService::formatDuration($p95) . ' · ' . number_format($point['requests']) . ' requests' }}">
                @if ($p95 !== null)
                    <div class="w-full max-w-[14px] rounded-t-[3px] {{ $tone }} transition-colors hover:bg-purple-600"
                        style="height: {{ $barHeight }}%"></div>
                @endif
            </div>
        @endforeach
    </div>
</div>
<div class="mt-1.5 flex justify-between text-[11px] tabular-nums text-slate-400">
    <span>{{ $series[0]['hour']->format(count($series) > 24 ? 'j M' : 'H:00') }}</span>
    <span>Now</span>
</div>
