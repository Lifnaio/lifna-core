@props([
    'actions', // Eloquent collection
    'title' => 'Activity',
    'viewAllUrl' => null,
    'showFilters' => true,
    'group' => true, // group by Just now / Today / Earlier
    'excludeActionId' => null, // hide a specific action (e.g., the one in the live strip)
])
@php
    $filter = request('activity_filter', 'all');
    $filters = [
        'all' => 'All',
        'failed' => 'Failed',
        'deploy' => 'Deploys',
        'sync' => 'Syncs',
        'cron' => 'Cron',
    ];
    $filtered = match ($filter) {
        'failed' => $actions->where('status', 'failed'),
        'deploy', 'sync', 'cron' => $actions->where('type', $filter),
        default => $actions,
    };
    if ($excludeActionId) {
        $filtered = $filtered->reject(fn($a) => $a->id === $excludeActionId);
    }

    $groups = ['Just now' => [], 'Today' => [], 'Earlier' => []];
    if ($group) {
        $now = now();
        foreach ($filtered as $a) {
            $diff = $now->diffInMinutes($a->created_at);
            if ($diff < 5) {
                $groups['Just now'][] = $a;
            } elseif ($a->created_at->isToday()) {
                $groups['Today'][] = $a;
            } else {
                $groups['Earlier'][] = $a;
            }
        }
    }
@endphp
<x-card>
    <x-slot:actions>
        @if ($viewAllUrl)
            <a href="{{ $viewAllUrl }}"
                class="text-xs font-medium text-purple-700 hover:text-purple-900 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded px-1">View all
                activity →</a>
        @endif
    </x-slot:actions>
    <x-slot:title>{{ $title }}</x-slot:title>

    @if ($showFilters)
        <div class="flex items-center gap-1 mb-3" role="tablist" aria-label="Activity filters">
            @foreach ($filters as $key => $label)
                @php $active = $filter === $key; @endphp
                <a href="{{ request()->fullUrlWithQuery(['activity_filter' => $key]) }}" role="tab" aria-selected="{{ $active ? 'true' : 'false' }}"
                    class="px-2.5 py-1 text-xs font-medium rounded-md focus:outline-none focus:ring-2 focus:ring-purple-500/30 {{ $active ? 'bg-purple-100 text-purple-800' : 'text-slate-500 hover:text-slate-900 hover:bg-slate-100' }}">
                    {{ $label }}
                </a>
            @endforeach
        </div>
    @endif

    @if ($filtered->isEmpty())
        <x-empty-state icon="lucide:activity" title="No activity yet" description="Deploys, syncs, and cron runs will appear here as they happen." />
    @elseif($group)
        <div class="-mx-6">
            @foreach ($groups as $label => $items)
                @if (!empty($items))
                    <div class="px-6 pt-4 pb-1.5 text-[10px] uppercase tracking-wider text-slate-400 font-semibold border-t border-slate-100 first:border-t-0">
                        {{ $label }}</div>
                    <div class="divide-y divide-slate-100">
                        @foreach ($items as $action)
                            <x-activity-item :action="$action" />
                        @endforeach
                    </div>
                @endif
            @endforeach
        </div>
    @else
        <div class="-mx-6 divide-y divide-slate-100">
            @foreach ($filtered as $action)
                <x-activity-item :action="$action" />
            @endforeach
        </div>
    @endif
</x-card>
