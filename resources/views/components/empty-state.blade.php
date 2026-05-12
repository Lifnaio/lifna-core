@props([
    'icon' => 'lucide:inbox',
    'title',
    'description' => null,
])
<div class="flex flex-col items-center justify-center text-center py-12 px-6">
    <div class="w-12 h-12 rounded-full bg-slate-100 flex items-center justify-center mb-4">
        <iconify-icon icon="{{ $icon }}" class="text-slate-500 text-2xl"></iconify-icon>
    </div>
    <h3 class="text-base font-semibold text-slate-900">{{ $title }}</h3>
    @if ($description)
        <p class="text-sm text-slate-500 mt-1 max-w-sm">{{ $description }}</p>
    @endif
    @isset($action)
        <div class="mt-5">{{ $action }}</div>
    @endisset
</div>
