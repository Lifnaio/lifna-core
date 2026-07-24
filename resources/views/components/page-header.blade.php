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
                @elseif (!empty($crumb['items']))
                    <details data-breadcrumb-menu class="group relative">
                        <summary
                            class="inline-flex cursor-pointer list-none items-center gap-1 rounded-md px-1 py-0.5 text-slate-700 transition-colors hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-purple-500/30 [&::-webkit-details-marker]:hidden">
                            {{ $crumb['label'] }}
                            <iconify-icon icon="lucide:chevron-down" class="text-xs transition-transform group-open:rotate-180"></iconify-icon>
                        </summary>
                        <div class="absolute left-0 top-full z-50 mt-1.5 w-72 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg shadow-slate-200/80">
                            @foreach ($crumb['items'] as $item)
                                <a href="{{ $item['url'] }}" @if (!empty($item['active'])) aria-current="page" @endif
                                    class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium transition-colors hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-purple-500/30 {{ !empty($item['active']) ? 'bg-purple-50 text-purple-900 hover:bg-purple-50' : 'text-slate-700' }}">
                                    @if (!empty($item['icon']))
                                        <iconify-icon icon="{{ $item['icon'] }}"
                                            class="text-base {{ !empty($item['active']) ? 'text-purple-700' : 'text-slate-500' }}"></iconify-icon>
                                    @endif
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate">{{ $item['label'] }}</span>
                                        @if (!empty($item['meta']))
                                            <span
                                                class="block truncate text-xs font-normal {{ !empty($item['active']) ? 'text-purple-700' : 'text-slate-500' }}">{{ $item['meta'] }}</span>
                                        @endif
                                    </span>
                                    @if (!empty($item['active']))
                                        <iconify-icon icon="lucide:check" class="text-base text-purple-700"></iconify-icon>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    </details>
                @else
                    <span class="text-slate-700">{{ $crumb['label'] }}</span>
                @endif
            @endforeach
        </nav>
        <script>
            if (!window.lifnaBreadcrumbMenuReady) {
                window.lifnaBreadcrumbMenuReady = true;

                document.addEventListener('DOMContentLoaded', () => {
                    const menus = Array.from(document.querySelectorAll('[data-breadcrumb-menu]'));
                    if (menus.length === 0) return;

                    const closeAll = except => {
                        menus.forEach(menu => {
                            if (menu !== except) menu.open = false;
                        });
                    };

                    menus.forEach(menu => {
                        menu.addEventListener('toggle', () => {
                            if (menu.open) closeAll(menu);
                        });
                    });

                    document.addEventListener('click', event => {
                        if (!menus.some(menu => menu.contains(event.target))) closeAll();
                    });

                    document.addEventListener('keydown', event => {
                        if (event.key === 'Escape') closeAll();
                    });
                });
            }
        </script>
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
