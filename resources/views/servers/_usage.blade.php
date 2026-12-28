@php
    /**
     * @var \App\Models\Server $server
     * @var string $range
     * @var list<array{date: string, cpu: int|null, memory: int|null, disk: int|null, load: float|null, cpu_max: int|null, memory_max: int|null}> $points
     * @var array{in: list<float|null>, out: list<float|null>}|null $network
     */
    $series = collect($points);
    $latest = $series->reverse()->first(fn(array $point): bool => $point['cpu'] !== null);
    $peak = fn(string $key): string => ($series->max($key === 'disk' ? 'disk' : $key . '_max') ?? 0) . '%';
    $now = fn(string $key): string => $latest === null ? '–' : $latest[$key] . '%';
    $average = fn(string $key): string => $latest === null ? '–' : round((float) $series->whereNotNull($key)->avg($key)) . '%';
    $cores = $server->capacity['cpu_cores'] ?? null;
    $labels = $series->map(fn(array $point): string => \Carbon\Carbon::parse($point['date'])->format($range === '24h' ? 'D H:i' : 'D j M'))->all();
    $charts = [['cpu', 'CPU', 'ink', $cores ? 'Load across ' . $cores . ' cores.' : null], ['memory', 'Memory', 'ink', null], ['disk', 'Disk', 'ink', null]];
    $speed = fn(float $bytes): string => match (true) {
        $bytes >= 1e6 => round($bytes / 1e6, 1) . ' MB/s',
        $bytes >= 1e3 => round($bytes / 1e3) . ' kB/s',
        default => round($bytes) . ' B/s',
    };
    $hasNetwork = $network !== null && collect([...$network['in'], ...$network['out']])->contains(fn(?float $value): bool => $value !== null);
    $networkPeak = fn(string $direction): string => $speed((float) max([0, ...array_filter($network[$direction] ?? [], is_float(...))]));
@endphp
{{-- Sticky and capped to the viewport so the panel stays in view when the table scrolls sideways on a phone. --}}
<div class="sticky left-0 max-w-[calc(100vw-2.5rem)] md:max-w-none" data-usage-panel-for="{{ $server->slug }}" data-usage-range="{{ $range }}">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h3 class="text-sm font-medium text-fg">Resources, last {{ \App\Services\ServerUsageService::RANGES[$range]['label'] }}</h3>
        <div class="flex gap-1" role="group" aria-label="Range">
            @foreach (\App\Services\ServerUsageService::RANGES as $key => $window)
                <x-lifna::button type="button" size="sm" :variant="$key === $range ? 'secondary' : 'ghost'" data-usage-range-button="{{ $key }}"
                    aria-pressed="{{ $key === $range ? 'true' : 'false' }}">{{ $key }}</x-lifna::button>
            @endforeach
        </div>
    </div>
    @if ($latest === null)
        <x-lifna::empty-state :level="4" icon="lucide:activity" title="No readings in this range"
            description="A server records its use every five minutes while it checks in." class="rounded-card border border-line bg-surface" />
    @else
        <div @class([
            'grid gap-4',
            'lg:grid-cols-2' => $hasNetwork,
            'lg:grid-cols-3' => !$hasNetwork,
        ])>
            @foreach ($charts as [$key, $title, $tone, $note])
                <x-lifna::chart :title="$title" :level="4" height="h-32" :max="100" :axis="true" missing="No reading" :labels="$labels"
                    :format="fn($value) => round($value) . '%'" :series="[['label' => $title, 'tone' => $tone, 'values' => $series->pluck($key)->all()]]" :stats="[
                        ['label' => 'Now', 'value' => $now($key)],
                        ['label' => 'Average', 'value' => $average($key)],
                        ['label' => 'Peak', 'value' => $peak($key)],
                    ]" :description="$note" data-usage-panel="{{ $key }}" />
            @endforeach
            @if ($hasNetwork)
                <x-lifna::chart title="Network" :level="4" height="h-32" :axis="true" missing="No reading" :labels="$labels" :format="$speed"
                    :series="[
                        ['label' => 'Out', 'tone' => 'ink', 'values' => $network['out']],
                        ['label' => 'In', 'tone' => 'grey', 'values' => $network['in']],
                    ]" :stats="[['label' => 'Peak out', 'value' => $networkPeak('out')], ['label' => 'Peak in', 'value' => $networkPeak('in')]]" data-usage-panel="network" />
            @endif
        </div>
    @endif
</div>
