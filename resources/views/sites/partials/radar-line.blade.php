@php
    /** @var list<array{values: list<int|null>, stroke: string, fill?: string}> $lines */
    $height ??= 'h-28';
    $format ??= fn($value) => number_format((int) $value);
    $count = max(1, count($lines[0]['values'] ?? []) - 1);
    $peak = max(1, ...array_map(fn($line) => max(array_map(fn($v) => (int) $v, $line['values']) ?: [0]), $lines));
    $point = fn(int $i, $v) => round(($i / $count) * 100, 2) . ',' . round(40 - ((int) $v / $peak) * 36, 2);
@endphp
<div class="relative {{ $height }}">
    <span class="absolute left-0 top-0 text-[11px] tabular-nums text-slate-400">{{ $format($peak) }}</span>
    <span class="absolute bottom-0 left-0 text-[11px] tabular-nums text-slate-400">0</span>
    <svg viewBox="0 0 100 40" preserveAspectRatio="none" class="absolute inset-y-0 left-8 right-0 h-full w-[calc(100%-2rem)] overflow-visible" role="img"
        aria-label="{{ $label ?? 'Trend' }}">
        <line x1="0" y1="4" x2="100" y2="4" class="stroke-slate-100" stroke-dasharray="1 1" vector-effect="non-scaling-stroke" />
        <line x1="0" y1="22" x2="100" y2="22" class="stroke-slate-100" stroke-dasharray="1 1" vector-effect="non-scaling-stroke" />
        <line x1="0" y1="40" x2="100" y2="40" class="stroke-slate-200" vector-effect="non-scaling-stroke" />
        @foreach ($lines as $line)
            @php($points = collect($line['values'])->map(fn($v, $i) => $point($i, $v ?? 0))->implode(' '))
            @if (!empty($line['fill']))
                <polygon points="0,40 {{ $points }} 100,40" class="{{ $line['fill'] }}" />
            @endif
            <polyline points="{{ $points }}" fill="none" class="{{ $line['stroke'] }}" stroke-width="1.5" stroke-linejoin="round"
                vector-effect="non-scaling-stroke" />
        @endforeach
    </svg>
</div>
