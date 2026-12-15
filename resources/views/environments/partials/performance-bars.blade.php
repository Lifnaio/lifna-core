@php
    /** @var list<array{hour: \Carbon\CarbonImmutable, requests: int, p95_ms: ?int}> $series */
    $height ??= 'h-24';
    $peak = max(array_map(fn($point) => (int) $point['p95_ms'], $series) ?: [0]);
@endphp
<div class="{{ $height }} flex items-end gap-px" role="img"
    aria-label="95th percentile response time per hour, peaking at {{ \App\Services\PerformanceService::formatDuration($peak ?: null) }}">
    @foreach ($series as $point)
        @php
            $p95 = $point['p95_ms'];
            $barHeight = $p95 && $peak > 0 ? max(6, (int) round(($p95 / $peak) * 100)) : 3;
            $tone = $p95 === null ? 'bg-slate-200' : ($p95 >= 2000 ? 'bg-purple-900' : ($p95 >= 800 ? 'bg-purple-600' : 'bg-purple-300'));
        @endphp
        <div class="flex h-full flex-1 items-end"
            title="{{ $point['hour']->timezone(config('app.timezone'))->format('D j M, H:00') }} · {{ $p95 === null ? 'no requests' : 'p95 ' . \App\Services\PerformanceService::formatDuration($p95) . ' · ' . number_format($point['requests']) . ' requests' }}">
            <div class="w-full rounded-t-sm {{ $tone }}" style="height: {{ $barHeight }}%"></div>
        </div>
    @endforeach
</div>
<div class="mt-1 flex justify-between text-[11px] tabular-nums text-slate-400">
    <span>{{ $series[0]['hour']->format(count($series) > 24 ? 'j M' : 'H:00') }}</span>
    <span>Now</span>
</div>
