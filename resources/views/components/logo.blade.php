@props([
    'markClass' => 'w-9 h-9 rounded-lg',
    'textClass' => 'text-xl font-extrabold text-slate-950',
    'showText' => true,
    'light' => false,
])

<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5']) }}>
    <span
        class="{{ $markClass }} relative inline-flex items-center justify-center overflow-hidden bg-gradient-to-br from-violet-500 via-purple-700 to-purple-900 shadow-sm shadow-purple-900/20">
        <span class="absolute inset-1.5 rounded-md bg-white/10"></span>
        <span class="absolute h-4 w-4 rounded-full border border-white/10 bg-white/10"></span>
        <span class="relative flex items-center gap-1">
            <span class="h-2 w-2 rounded-full border-2 border-white bg-white/20"></span>
            <span class="h-1 w-1 rounded-full bg-white/80"></span>
            <span class="h-2 w-2 rounded-full border-2 border-white bg-white/20"></span>
        </span>
    </span>
    @if ($showText)
        <span class="{{ $textClass }}">{{ config('app.name', 'Lifna') }}</span>
    @endif
</span>
