@php
    /**
     * @var \App\Models\Server $server
     * @var string $range
     * @var list<array{date: string, cpu: int|null, memory: int|null, disk: int|null, load: float|null, cpu_max: int|null, memory_max: int|null}> $points
     */
    $series = collect($points);
    $latest = $series->reverse()->first(fn(array $point): bool => $point['cpu'] !== null);
    $empty =
        $latest === null
            ? [
                'icon' => 'lucide:activity',
                'title' => 'No readings in this range',
                'description' => 'The Pod records its use every five minutes while it checks in.',
            ]
            : null;
    $peak = fn(string $key): string => ($series->max($key === 'disk' ? 'disk' : $key . '_max') ?? 0) . '%';
    $now = fn(string $key): string => $latest === null ? '—' : $latest[$key] . '%';
    $dateFormat = $range === '24h' ? 'D H:i' : 'j M';
    $cores = $server->capacity['cpu_cores'] ?? null;
@endphp
{{-- Sticky and capped to the viewport so the panel stays in view when the table scrolls sideways on a phone. --}}
<div class="sticky left-0 max-w-[calc(100vw-2.5rem)] overflow-hidden rounded-xl border border-slate-200 bg-white md:max-w-none"
    data-usage-panel-for="{{ $server->slug }}" data-usage-range="{{ $range }}">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-3">
        <div class="flex items-center gap-2 text-sm">
            <iconify-icon icon="lucide:activity" class="text-slate-400" aria-hidden="true"></iconify-icon>
            <h3 class="font-medium text-slate-900">Resources</h3>
            <span class="text-slate-500">last {{ \App\Services\ServerUsageService::RANGES[$range]['label'] }}</span>
        </div>
        <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-xs font-medium" role="group" aria-label="Range">
            @foreach (\App\Services\ServerUsageService::RANGES as $key => $window)
                <button type="button" data-usage-range-button="{{ $key }}" aria-pressed="{{ $key === $range ? 'true' : 'false' }}"
                    class="rounded-md px-2.5 py-1 {{ $key === $range ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-900' }}">{{ $key }}</button>
            @endforeach
        </div>
    </div>
    <div class="grid divide-y divide-slate-100 md:grid-cols-3 md:divide-x md:divide-y-0">
        @include('sites._usage_chart', [
            'title' => 'CPU',
            'chartId' => 'server-' . $server->id . '-cpu',
            'series' => $series,
            'legend' => $cores ? [['label' => 'Load across ' . $cores . ' cores', 'dot' => 'bg-purple-700']] : [],
            'summary' => [['label' => 'Now', 'value' => $now('cpu')], ['label' => 'Peak', 'value' => $peak('cpu')]],
            'empty' => $empty,
            'height' => 'h-32',
            'dateFormat' => $dateFormat,
        ])
        @include('sites._usage_chart', [
            'title' => 'Memory',
            'chartId' => 'server-' . $server->id . '-memory',
            'series' => $series,
            'summary' => [['label' => 'Now', 'value' => $now('memory')], ['label' => 'Peak', 'value' => $peak('memory')]],
            'empty' => $empty,
            'height' => 'h-32',
            'dateFormat' => $dateFormat,
        ])
        @include('sites._usage_chart', [
            'title' => 'Disk',
            'chartId' => 'server-' . $server->id . '-disk',
            'series' => $series,
            'summary' => [['label' => 'Now', 'value' => $now('disk')], ['label' => 'Peak', 'value' => $peak('disk')]],
            'empty' => $empty,
            'height' => 'h-32',
            'dateFormat' => $dateFormat,
        ])
    </div>
</div>
