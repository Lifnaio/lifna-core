@php
    /** @var array{label:string,value:int|string,sub:string,icon:string,tone:string} $stat */
    /** @var array<string,string> $toneRing */
@endphp
<div class="flex items-start justify-between gap-2">
    <div class="min-w-0">
        <p class="text-xs text-slate-600 font-medium">{{ $stat['label'] }}</p>
        <p class="text-2xl font-bold text-slate-900 mt-0.5 tabular-nums">{{ $stat['value'] }}</p>
    </div>
    <div class="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0 {{ $toneRing[$stat['tone']] ?? $toneRing['neutral'] }}" aria-hidden="true">
        <iconify-icon icon="{{ $stat['icon'] }}" class="text-lg"></iconify-icon>
    </div>
</div>
<p class="text-xs text-slate-600 mt-2">{{ $stat['sub'] }}</p>
