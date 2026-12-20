<x-app-layout title="Activity" :currentSite="$site">
    <x-page-header title="Activity" icon="lucide:activity" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => 'Activity']]" />

    @php
        $filters = [
            'all' => 'All',
            'failed' => 'Failed',
            'deploy' => 'Deploys',
            'sync' => 'Syncs',
            'cron' => 'Cron',
        ];
    @endphp

    <x-card padding="p-0">
        <div class="flex items-center gap-1 px-5 py-3 border-b border-line" role="tablist" aria-label="Activity filters">
            @foreach ($filters as $key => $label)
                @php $active = $filter === $key; @endphp
                <a href="{{ route('actions.index', [$site->slug, 'activity_filter' => $key]) }}" role="tab" aria-selected="{{ $active ? 'true' : 'false' }}"
                    class="px-2.5 py-1 text-xs font-medium rounded-md focus:outline-none focus:ring-2 focus:ring-accent/30 {{ $active ? 'bg-accent-soft text-accent-fg' : 'text-fg-muted hover:text-fg hover:bg-subtle' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>

        @if ($actions->isEmpty())
            <x-empty-state icon="lucide:activity" title="No activity yet" description="Deploys, syncs, and cron runs will appear here as they happen." />
        @else
            <div class="divide-y divide-line">
                @foreach ($actions as $action)
                    <x-activity-item :action="$action" />
                @endforeach
            </div>
        @endif
    </x-card>

    <div class="mt-4">{{ $actions->links() }}</div>
</x-app-layout>
