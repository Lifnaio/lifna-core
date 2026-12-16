{{-- One nav for site-wide and environment settings, so both pages look like the same place. --}}
@php
    $onEnvPage = $scope === 'environment';
    $envUrl = fn(string $id): string => $onEnvPage ? '#' . $id : route('environments.settings', [$site->slug, $env->slug]) . '#' . $id;
    $siteUrl = fn(string $id): string => $onEnvPage ? route('sites.settings', ['slug' => $site->slug, 'environment' => $env->slug]) . '#' . $id : '#' . $id;
    $link = 'flex items-center gap-2 rounded-lg px-3 py-1.5 text-sm text-slate-600 hover:bg-white hover:text-slate-900';
    $heading = 'px-3 text-[11px] font-semibold uppercase tracking-wider text-slate-500';
    $chip =
        'inline-flex shrink-0 items-center gap-1.5 rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:text-slate-900';
    $scopeTab = 'min-w-0 flex-1 inline-flex min-h-8 items-center justify-center gap-1.5 rounded-md px-3 text-sm font-semibold';
    $currentSections = $onEnvPage ? $envSections : collect($siteGroups)->flatten(1)->all();
@endphp

<nav aria-label="Settings sections" data-settings-nav data-settings-scope="{{ $scope }}" class="min-w-0">
    <div class="space-y-3 lg:hidden">
        @if ($env && $canEditSite)
            <div class="flex rounded-lg bg-slate-100 p-1" role="group" aria-label="Settings scope">
                <a href="{{ $onEnvPage ? '#' : route('environments.settings', [$site->slug, $env->slug]) }}"
                    @if ($onEnvPage) aria-current="page" @endif
                    class="{{ $scopeTab }} {{ $onEnvPage ? 'bg-white text-slate-950 shadow-sm ring-1 ring-slate-200' : 'text-slate-500' }}">
                    <iconify-icon icon="lucide:git-branch" class="text-sm shrink-0"></iconify-icon> <span class="truncate">{{ $env->name }}</span>
                </a>
                <a href="{{ $onEnvPage ? route('sites.settings', ['slug' => $site->slug, 'environment' => $env->slug]) : '#' }}"
                    @unless ($onEnvPage) aria-current="page" @endunless
                    class="{{ $scopeTab }} {{ $onEnvPage ? 'text-slate-500' : 'bg-white text-slate-950 shadow-sm ring-1 ring-slate-200' }}">
                    <iconify-icon icon="lucide:layers" class="text-sm"></iconify-icon> Site-wide
                </a>
            </div>
        @endif
        <div class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-1">
            @foreach ($currentSections as $section)
                <a href="#{{ $section['id'] }}" data-settings-nav-link="{{ $section['id'] }}" class="{{ $chip }}">
                    <iconify-icon icon="{{ $section['icon'] }}" class="text-sm"></iconify-icon>
                    {{ $section['label'] }}
                    @if (!empty($section['attention']))
                        <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                    @endif
                </a>
            @endforeach
        </div>
    </div>

    <div class="sticky top-4 hidden max-h-[calc(100vh-2rem)] space-y-6 overflow-y-auto pb-4 lg:block">
        @if ($env)
            <div data-settings-nav-scope="environment">
                <p class="{{ $heading }}">Environment</p>
                @if ($environments->count() > 1)
                    <label for="settings-environment" class="sr-only">Environment</label>
                    <select id="settings-environment" data-settings-environment-switch onchange="window.location.href = this.value"
                        class="mx-3 mt-1.5 block w-[calc(100%-1.5rem)] rounded-lg border-slate-200 py-1.5 text-sm font-medium text-slate-900 shadow-sm focus:border-purple-700 focus:ring-purple-700">
                        @foreach ($environments as $option)
                            <option value="{{ route('environments.settings', [$site->slug, $option->slug]) }}" @selected($option->id === $env->id)>
                                {{ $option->name }}</option>
                        @endforeach
                    </select>
                @else
                    <p class="mt-1 px-3 text-sm font-medium text-slate-900">{{ $env->name }}</p>
                @endif
                <ul class="mt-2 space-y-0.5">
                    @foreach ($envSections as $section)
                        <li>
                            <a href="{{ $envUrl($section['id']) }}" @if ($onEnvPage) data-settings-nav-link="{{ $section['id'] }}" @endif
                                class="{{ $link }}">
                                <iconify-icon icon="{{ $section['icon'] }}" class="text-base text-slate-400"></iconify-icon>
                                <span class="min-w-0 flex-1 truncate">{{ $section['label'] }}</span>
                                @if ($section['hint'] !== null)
                                    <span
                                        class="shrink-0 text-xs {{ !empty($section['attention']) ? 'font-medium text-amber-700' : 'text-slate-400' }}">{{ $section['hint'] }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($canEditSite)
            <div data-settings-nav-scope="site">
                <p class="{{ $heading }}">Site-wide</p>
                <p class="mt-0.5 px-3 text-xs text-slate-400">Shared by every environment</p>
                <div class="mt-2 space-y-3">
                    @foreach ($siteGroups as $group => $sections)
                        <ul class="space-y-0.5" aria-label="{{ $group }}">
                            @foreach ($sections as $section)
                                <li>
                                    <a href="{{ $siteUrl($section['id']) }}"
                                        @unless ($onEnvPage) data-settings-nav-link="{{ $section['id'] }}" @endunless
                                        class="{{ $link }}">
                                        <iconify-icon icon="{{ $section['icon'] }}" class="text-base text-slate-400"></iconify-icon>
                                        <span class="min-w-0 flex-1 truncate">{{ $section['label'] }}</span>
                                        @if ($section['hint'] !== null)
                                            <span
                                                class="shrink-0 text-xs {{ !empty($section['attention']) ? 'font-medium text-amber-700' : 'text-slate-400' }}">{{ $section['hint'] }}</span>
                                        @endif
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</nav>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const links = document.querySelectorAll('[data-settings-nav-link]');
        const activeClasses = ['bg-white', 'text-purple-700', 'font-semibold', 'shadow-sm'];
        const setActive = (id) => {
            links.forEach((link) => {
                const active = link.dataset.settingsNavLink === id;
                activeClasses.forEach((cls) => link.classList.toggle(cls, active));
                link.toggleAttribute('aria-current', active);
            });
        };
        const sections = [...new Set([...links].map((link) => link.dataset.settingsNavLink))]
            .map((id) => document.getElementById(id))
            .filter(Boolean);
        const observer = new IntersectionObserver((entries) => {
            const visible = entries.filter((entry) => entry.isIntersecting)
                .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
            if (visible.length) {
                setActive(visible[0].target.id);
            }
        }, {
            rootMargin: '0px 0px -60% 0px'
        });
        sections.forEach((section) => observer.observe(section));
        setActive(location.hash.slice(1) || sections[0]?.id);
    });
</script>
