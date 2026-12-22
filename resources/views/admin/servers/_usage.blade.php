@php
    /**
     * @var \App\Models\Server $server
     * @var string $range
     * @var list<array{date: string, cpu: int|null, memory: int|null, disk: int|null, load: float|null, cpu_max: int|null, memory_max: int|null}> $points
     */
    $series = collect($points);
    $latest = $series->reverse()->first(fn(array $point): bool => $point['cpu'] !== null);
    $peak = fn(string $key): string => ($series->max($key === 'disk' ? 'disk' : $key . '_max') ?? 0) . '%';
    $now = fn(string $key): string => $latest === null ? '–' : $latest[$key] . '%';
    $cores = $server->capacity['cpu_cores'] ?? null;
    $labels = $series->map(fn(array $point): string => \Carbon\Carbon::parse($point['date'])->format($range === '24h' ? 'D H:i' : 'D j M'))->all();
    $charts = [
        ['cpu', 'CPU', 'accent', $cores ? 'Load across ' . $cores . ' cores.' : null],
        ['memory', 'Memory', 'grey', null],
        ['disk', 'Disk', 'ink', null],
    ];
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
        <div class="grid gap-4 lg:grid-cols-3">
            @foreach ($charts as [$key, $title, $tone, $note])
                <x-lifna::chart :title="$title" :level="4" height="h-32" :max="100" :axis="true" missing="No reading" :labels="$labels"
                    :format="fn($value) => round($value) . '%'" :series="[['label' => $title, 'tone' => $tone, 'values' => $series->pluck($key)->all()]]" :stats="[['label' => 'Now', 'value' => $now($key)], ['label' => 'Peak', 'value' => $peak($key)]]" :description="$note" data-usage-panel="{{ $key }}" />
            @endforeach
        </div>
    @endif
</div>
