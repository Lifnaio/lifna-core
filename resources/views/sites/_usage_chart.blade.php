@php
    /**
     * @var string $title
     * @var string $chartId
     * @var array<int, array<string, mixed>>|\Illuminate\Support\Collection<int, array<string, mixed>> $series
     * @var array<int, array{label: string, dot: string}> $legend
     * @var array<int, array{label: string, value: string}> $summary
     * @var array{icon: string, title: string, description: string}|null $empty
     */
    $legend ??= [];
    $summary ??= [];
    $empty ??= null;
    $height ??= 'h-40';
    $seriesList = collect($series)->values();
    $firstDate = $seriesList->first()['date'] ?? null;
    $lastDate = $seriesList->last()['date'] ?? null;
@endphp
<div class="px-4 pt-3.5 pb-3 min-w-0" data-usage-panel="{{ $chartId }}">
    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h4 class="text-sm font-medium text-slate-900">{{ $title }}</h4>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
            @foreach ($legend as $item)
                <span class="inline-flex items-center gap-1.5">
                    <span class="w-0.5 h-2.5 rounded-full {{ $item['dot'] }}" aria-hidden="true"></span>{{ $item['label'] }}
                </span>
            @endforeach
            @foreach ($summary as $item)
                <span>{{ $item['label'] }} <span class="ml-0.5 font-semibold text-slate-900 tabular-nums">{{ $item['value'] }}</span></span>
            @endforeach
        </div>
    </div>
    @if ($empty)
        <div class="{{ $height }} mt-2 flex flex-col items-center justify-center text-center rounded-lg border border-dashed border-slate-200">
            <iconify-icon icon="{{ $empty['icon'] }}" class="text-lg text-slate-400" aria-hidden="true"></iconify-icon>
            <p class="mt-1 text-xs font-medium text-slate-700">{{ $empty['title'] }}</p>
            <p class="mt-0.5 max-w-xs text-xs text-slate-500">{{ $empty['description'] }}</p>
        </div>
    @else
        <div class="relative {{ $height }} mt-2">
            <canvas id="{{ $chartId }}" data-series='@json($seriesList)' data-label="{{ $title }}" role="img"
                aria-label="{{ $title }} chart"></canvas>
        </div>
        <div class="mt-1 flex justify-between text-[11px] text-slate-400 tabular-nums">
            <span>{{ $firstDate ? \Carbon\Carbon::parse($firstDate)->format('j M') : '' }}</span>
            <span>{{ $lastDate ? \Carbon\Carbon::parse($lastDate)->format('j M') : '' }}</span>
        </div>
    @endif
</div>
