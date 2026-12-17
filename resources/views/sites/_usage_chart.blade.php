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
    $dateFormat ??= 'j M';
    $seriesList = collect($series)->values();
    $firstDate = $seriesList->first()['date'] ?? null;
    $lastDate = $seriesList->last()['date'] ?? null;
@endphp
<div class="px-5 pt-4 pb-4 min-w-0" data-usage-panel="{{ $chartId }}">
    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
        <div class="min-w-0">
            <h4 class="text-sm font-medium text-slate-700">{{ $title }}</h4>
            @if ($legend)
                <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                    @foreach ($legend as $item)
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-2 h-2 rounded-sm {{ $item['dot'] }}" aria-hidden="true"></span>{{ $item['label'] }}
                        </span>
                    @endforeach
                </div>
            @endif
        </div>
        @if ($summary)
            <dl class="flex items-start gap-5 text-right">
                @foreach ($summary as $item)
                    <div>
                        <dt class="text-xs text-slate-500">{{ $item['label'] }}</dt>
                        <dd class="text-base font-semibold text-slate-900 tabular-nums">{{ $item['value'] }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </div>
    @if ($empty)
        <div class="{{ $height }} mt-3 flex flex-col items-center justify-center text-center rounded-lg border border-dashed border-slate-200">
            <iconify-icon icon="{{ $empty['icon'] }}" class="text-lg text-slate-400" aria-hidden="true"></iconify-icon>
            <p class="mt-1 text-xs font-medium text-slate-700">{{ $empty['title'] }}</p>
            <p class="mt-0.5 max-w-xs text-xs text-slate-500">{{ $empty['description'] }}</p>
        </div>
    @else
        <div class="relative {{ $height }} mt-3">
            <canvas id="{{ $chartId }}" data-series='@json($seriesList)' data-label="{{ $title }}" role="img"
                aria-label="{{ $title }} chart"></canvas>
        </div>
        <div class="mt-1 flex justify-between text-[11px] text-slate-400 tabular-nums">
            <span>{{ $firstDate ? \Carbon\Carbon::parse($firstDate)->format($dateFormat) : '' }}</span>
            <span>{{ $lastDate ? \Carbon\Carbon::parse($lastDate)->format($dateFormat) : '' }}</span>
        </div>
    @endif
</div>
