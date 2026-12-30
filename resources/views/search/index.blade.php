<x-app-layout title="Search">
    <x-page-header title="Search" :subtitle="$query !== '' ? 'Results for ' . $query . '.' : 'Find sites, environments, deploys, and recent activity.'" />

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
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr),22rem]">
            <div class="space-y-6">
                <x-card :level="2" title="Sites" :subtitle="$sites->count() . ' matching site' . ($sites->count() === 1 ? '' : 's')" padding="p-0">
                    @if ($sites->isEmpty())
                        <div class="px-5 py-5 text-sm text-fg-muted">No sites matched.</div>
                    @else
                        <div class="divide-y divide-line">
                            @foreach ($sites as $site)
                                <a href="{{ route('sites.show', $site->slug) }}"
                                    class="flex items-center justify-between gap-4 px-5 py-3 transition-colors hover:bg-subtle">
                                    <span class="min-w-0">
                                        <span class="block truncate text-sm font-medium text-fg">{{ $site->name }}</span>
                                        <span class="mt-1 block truncate font-mono text-xs text-fg-muted">
                                            {{ parse_url($site->default_domain_url, PHP_URL_HOST) }}
                                        </span>
                                    </span>
                                    @php($siteState = $site->status === 'active' ? ['success', 'Live'] : ($site->status === 'failed' ? ['danger', 'Failed'] : ['neutral', ucfirst(str_replace('_', ' ', $site->status))]))
                                    <span class="flex items-center gap-1.5 text-xs text-fg-muted"><x-lifna::status-dot :tone="$siteState[0]"
                                            :label="$siteState[1]" />{{ $siteState[1] }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </x-card>

                <x-card :level="2" title="Environments" :subtitle="$environments->count() . ' matching environment' . ($environments->count() === 1 ? '' : 's')" padding="p-0">
                    @if ($environments->isEmpty())
                        <div class="px-5 py-5 text-sm text-fg-muted">No environments matched.</div>
                    @else
                        <div class="divide-y divide-line">
                            @foreach ($environments as $environment)
                                <a href="{{ route('environments.show', [$environment->site->slug, $environment->slug]) }}"
                                    class="flex items-center justify-between gap-4 px-5 py-3 transition-colors hover:bg-subtle">
                                    <span class="min-w-0">
                                        <span class="block truncate text-sm font-medium text-fg">{{ $environment->site->name }} ·
                                            {{ $siteOverview->environmentLabel($environment) }}</span>
                                        <span
                                            class="mt-1 block truncate font-mono text-xs text-fg-muted">{{ collect([$environment->name, $environment->branch])->filter()->unique()->implode(' · ') }}</span>
                                    </span>
                                    @php($state = $siteOverview->environmentState($environment, $notLive[$environment->site_id]))
                                    <span class="flex items-center gap-1.5 text-xs text-fg-muted"><x-lifna::status-dot :tone="$state[0]"
                                            :label="$state[1]" />{{ $state[1] }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </x-card>
            </div>

            <aside>
                <x-card :level="2" title="Recent activity" :subtitle="$actions->count() . ' matching action' . ($actions->count() === 1 ? '' : 's')" padding="p-0">
                    @if ($actions->isEmpty())
                        <div class="px-5 py-5 text-sm text-fg-muted">No recent activity matched.</div>
                    @else
                        <div class="divide-y divide-line">
                            @foreach ($actions as $action)
                                <a href="{{ route('actions.show', [$action->site->slug, $action]) }}" class="block px-5 py-3 transition-colors hover:bg-subtle">
                                    <span class="flex items-center gap-2">
                                        <iconify-icon icon="{{ $action->activity_icon }}" class="text-base text-fg-muted"></iconify-icon>
                                        <span class="truncate text-sm font-medium text-fg">{{ $action->type_label }}</span>
                                    </span>
                                    <span class="mt-1 block line-clamp-2 text-xs text-fg-muted">{{ $action->message ?: $action->status }}</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </x-card>
            </aside>
        </div>
    @endif
</x-app-layout>
