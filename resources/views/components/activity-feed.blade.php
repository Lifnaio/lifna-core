@props([
    'actions',                    // Eloquent collection
    'title' => 'Recent activity',
    'viewAllUrl' => null,
    'showFilters' => true,
])
@php
    $filter = request('activity_filter', 'all');
    $filters = [
        'all'    => 'All',
        'failed' => 'Failed',
        'deploy' => 'Deploys',
        'sync'   => 'Syncs',
        'cron'   => 'Cron',
    ];
    $filtered = match ($filter) {
        'failed' => $actions->where('status', 'failed'),
        'deploy', 'sync', 'cron' => $actions->where('type', $filter),
        default  => $actions,
    };
@endphp
<x-card>
    <x-slot:actions>
        @if($viewAllUrl)
        <a href="{{ $viewAllUrl }}" class="text-xs font-medium text-purple-700 hover:text-purple-900">View all activity →</a>
        @endif
    </x-slot:actions>
    <x-slot:title>{{ $title }}</x-slot:title>

    @if($showFilters)
    <div class="flex items-center gap-1 mb-3">
        @foreach($filters as $key => $label)
        @php $active = $filter === $key; @endphp
        <a href="{{ request()->fullUrlWithQuery(['activity_filter' => $key]) }}"
           class="px-2.5 py-1 text-xs font-medium rounded-md {{ $active ? 'bg-purple-100 text-purple-800' : 'text-slate-500 hover:text-slate-900 hover:bg-slate-100' }}">
            {{ $label }}
        </a>
        @endforeach
    </div>
    @endif

    @if($filtered->isEmpty())
    <x-empty-state icon="lucide:activity" title="No activity yet"
                   description="Deploys, syncs, and cron runs will appear here as they happen." />
    @else
    <div class="-mx-6 divide-y divide-slate-100">
        @foreach($filtered as $action)
            <x-activity-item :action="$action" />
        @endforeach
    </div>
    @endif
</x-card>
