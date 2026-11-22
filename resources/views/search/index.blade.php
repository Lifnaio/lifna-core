<x-app-layout title="Search">
    <x-page-header title="Search" :subtitle="$query !== '' ? 'Results for ' . $query . '.' : 'Find sites, environments, deploys, and recent activity.'" icon="lucide:search" />

    @if ($query === '')
        <x-card>
            <x-empty-state icon="lucide:search" title="Search Lifna"
                description="Use the search field above to jump to a site, branch, deployment, or recent action." />
        </x-card>
    @elseif ($sites->isEmpty() && $environments->isEmpty() && $actions->isEmpty())
        <x-card>
            <x-empty-state icon="lucide:search-x" title="No results found"
                description="Try a site name, branch name, domain, deployment status, or action message." />
        </x-card>
    @else
        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr),22rem]">
            <div class="space-y-6">
                <x-card title="Sites" :subtitle="$sites->count() . ' matching site' . ($sites->count() === 1 ? '' : 's')" padding="p-0">
                    @if ($sites->isEmpty())
                        <div class="px-6 py-5 text-sm text-slate-500">No sites matched.</div>
                    @else
                        <div class="divide-y divide-slate-100">
                            @foreach ($sites as $site)
                                <a href="{{ route('sites.show', $site->slug) }}"
                                    class="flex items-center justify-between gap-4 px-6 py-4 transition-colors hover:bg-slate-50">
                                    <span class="min-w-0">
                                        <span class="block truncate text-sm font-bold text-slate-950">{{ $site->name }}</span>
                                        <span class="mt-1 block truncate font-mono text-xs text-slate-500">
                                            {{ $site->custom_domain ?: $site->slug . '.' . config('lifna.domain') }}
                                        </span>
                                    </span>
                                    <x-badge :tone="$site->status === 'active' ? 'success' : ($site->status === 'failed' ? 'danger' : 'neutral')">
                                        {{ str_replace('_', ' ', $site->status) }}
                                    </x-badge>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </x-card>

                <x-card title="Environments" :subtitle="$environments->count() . ' matching environment' . ($environments->count() === 1 ? '' : 's')" padding="p-0">
                    @if ($environments->isEmpty())
                        <div class="px-6 py-5 text-sm text-slate-500">No environments matched.</div>
                    @else
                        <div class="divide-y divide-slate-100">
                            @foreach ($environments as $environment)
                                <a href="{{ route('environments.show', [$environment->site->slug, $environment->slug]) }}"
                                    class="flex items-center justify-between gap-4 px-6 py-4 transition-colors hover:bg-slate-50">
                                    <span class="min-w-0">
                                        <span class="block truncate text-sm font-bold text-slate-950">{{ $environment->site->name }} ·
                                            {{ $environment->name }}</span>
                                        <span class="mt-1 block truncate font-mono text-xs text-slate-500">{{ $environment->branch }}</span>
                                    </span>
                                    <x-badge :tone="$environment->status === 'active' ? 'success' : ($environment->status === 'failed' ? 'danger' : 'neutral')">
                                        {{ str_replace('_', ' ', $environment->status) }}
                                    </x-badge>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </x-card>
            </div>

            <aside>
                <x-card title="Recent activity" :subtitle="$actions->count() . ' matching action' . ($actions->count() === 1 ? '' : 's')" padding="p-0">
                    @if ($actions->isEmpty())
                        <div class="px-6 py-5 text-sm text-slate-500">No recent activity matched.</div>
                    @else
                        <div class="divide-y divide-slate-100">
                            @foreach ($actions as $action)
                                <a href="{{ route('actions.show', [$action->site->slug, $action]) }}"
                                    class="block px-6 py-4 transition-colors hover:bg-slate-50">
                                    <span class="flex items-center gap-2">
                                        <iconify-icon icon="{{ $action->activity_icon }}" class="text-base text-slate-500"></iconify-icon>
                                        <span class="truncate text-sm font-bold text-slate-950">{{ $action->type_label }}</span>
                                    </span>
                                    <span class="mt-1 block line-clamp-2 text-xs text-slate-500">{{ $action->message ?: $action->status }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </x-card>
            </aside>
        </div>
    @endif
</x-app-layout>
