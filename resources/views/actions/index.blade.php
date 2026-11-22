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
        <div class="flex items-center gap-1 px-5 py-3 border-b border-slate-100" role="tablist" aria-label="Activity filters">
            @foreach ($filters as $key => $label)
                @php $active = $filter === $key; @endphp
                <a href="{{ route('actions.index', [$site->slug, 'activity_filter' => $key]) }}" role="tab" aria-selected="{{ $active ? 'true' : 'false' }}"
                    class="px-2.5 py-1 text-xs font-medium rounded-md focus:outline-none focus:ring-2 focus:ring-purple-500/30 {{ $active ? 'bg-purple-100 text-purple-800' : 'text-slate-500 hover:text-slate-900 hover:bg-slate-100' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>

        @if ($actions->isEmpty())
            <x-empty-state icon="lucide:activity" title="No activity yet" description="Deploys, syncs, and cron runs will appear here as they happen." />
        @else
            <div class="divide-y divide-slate-100">
                @foreach ($actions as $action)
                    <x-activity-item :action="$action" />
                @endforeach
            </div>
        @endif
    </x-card>

    <div class="mt-4">{{ $actions->links() }}</div>
</x-app-layout>
