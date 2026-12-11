@props([
    'label',
    'used', // float, in same units as quota
    'quota', // float
    'unit' => 'MB',
    'decimals' => 1,
    'segments' => null, // optional [['label' => 'DB', 'value' => 12.4, 'tone' => 'primary'], …]
])
@php
    $pct = $quota > 0 ? $used / $quota : 0;
    $hard = $pct >= 1.0;
    $warn = !$hard && $pct >= 0.8;
    $primary = $hard ? 'bg-red-600' : ($warn ? 'bg-amber-500' : 'bg-purple-700');
    $tonesMap = [
        'primary' => $primary,
        'secondary' => $hard ? 'bg-red-300' : ($warn ? 'bg-amber-300' : 'bg-purple-300'),
    ];
@endphp
<div {{ $attributes }}>
    <div class="flex items-center justify-between text-xs text-slate-500">
        <span class="font-medium text-slate-700">{{ $label }}</span>
        <span class="{{ $hard ? 'text-red-700 font-semibold' : ($warn ? 'text-amber-700 font-semibold' : 'text-slate-600') }}">
            {{ number_format($used, $decimals) }} / {{ number_format($quota) }} {{ $unit }} · {{ number_format(min($pct, 9.99) * 100, 0) }}%
        </span>
    </div>
    <div class="mt-1.5 h-2 bg-slate-100 rounded-full overflow-hidden flex">
        @if ($segments)
            @foreach ($segments as $seg)
                @php
                    $segPct = $quota > 0 ? min(100, ($seg['value'] / $quota) * 100) : 0;
                    $cls = $tonesMap[$seg['tone'] ?? 'primary'] ?? $tonesMap['primary'];
                @endphp
                <div class="h-full {{ $cls }}" style="width: {{ $segPct }}%"
                    title="{{ $seg['label'] }}: {{ number_format($seg['value'], 1) }} {{ $unit }}"></div>
            @endforeach
        @else
            <div class="h-full {{ $primary }}" style="width: {{ min(100, $pct * 100) }}%"></div>
        @endif
    </div>
    @if ($segments)
        <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
            @foreach ($segments as $seg)
                @php $cls = $tonesMap[$seg['tone'] ?? 'primary'] ?? $tonesMap['primary']; @endphp
                <span class="flex items-center gap-1.5">
                    <span class="inline-block w-2 h-2 rounded-sm {{ $cls }}"></span>
                    {{ $seg['label'] }} <span class="font-medium text-slate-700">{{ number_format($seg['value'], 1) }} {{ $unit }}</span>
                </span>
            @endforeach
        </div>
    @endif
</div>
