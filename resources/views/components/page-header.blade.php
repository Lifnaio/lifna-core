@props([
    'title',
    'subtitle' => null,
    'breadcrumbs' => [], // [['label' => 'Site', 'url' => '/sites/x'], …]
    'icon' => null,
])
<header class="mb-7">
    @if (count($breadcrumbs) > 0)
        <nav class="flex items-center gap-2 text-sm text-slate-500 mb-2" aria-label="Breadcrumb">
            @foreach ($breadcrumbs as $i => $crumb)
                @if ($i > 0)
                    <span class="text-slate-300">›</span>
                @endif
                @if (!empty($crumb['url']))
                    <a href="{{ $crumb['url'] }}" class="hover:text-slate-900 transition-colors">{{ $crumb['label'] }}</a>
                @else
                    <span class="text-slate-700">{{ $crumb['label'] }}</span>
                @endif
            @endforeach
        </nav>
    @endif
    <div
        class="flex flex-col gap-4 rounded-2xl border border-slate-200 bg-white px-5 py-5 shadow-sm shadow-slate-200/70 sm:flex-row sm:items-start sm:justify-between sm:px-6">
        <div class="min-w-0">
            <div class="flex items-center gap-3">
                @if ($icon)
                    <div class="w-11 h-11 rounded-2xl bg-purple-100 flex items-center justify-center flex-shrink-0"><iconify-icon icon="{{ $icon }}"
                            class="text-purple-700 text-xl"></iconify-icon></div>
                @endif
                <div class="min-w-0">
                    <h1 class="text-2xl font-bold text-slate-900 truncate">{{ $title }}</h1>
                    @if ($subtitle)
                        <p class="text-sm text-slate-500 mt-0.5">{{ $subtitle }}</p>
                    @endif
                </div>
            </div>
            @isset($meta)
                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-600">{{ $meta }}</div>
            @endisset
        </div>
        @isset($actions)
            <div class="flex items-center gap-2 flex-shrink-0">{{ $actions }}</div>
        @endisset
    </div>
</header>
