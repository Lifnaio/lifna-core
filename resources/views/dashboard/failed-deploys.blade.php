<x-app-layout title="Failed Deploys">
    <x-page-header title="Failed deploys" subtitle="Deployments from the last 24 hours that need attention." icon="lucide:rocket">
        <x-slot:actions>
            <x-button :href="route('dashboard')" variant="secondary" icon="lucide:arrow-left">Dashboard</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card padding="p-0">
        @if ($actions->isEmpty())
            <x-empty-state icon="lucide:check-circle-2" title="All deploys healthy" description="No failed deployments in the last 24 hours." />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($actions as $action)
                    <li class="px-5 py-4">
                        <div class="flex items-start justify-between gap-4">
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <iconify-icon icon="lucide:x-circle" class="text-red-600 text-base flex-shrink-0"></iconify-icon>
                                    <a href="{{ route('actions.show', [$action->site->slug, $action->id]) }}"
                                        class="font-semibold text-sm text-slate-900 truncate hover:text-purple-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded">
                                        {{ $action->site?->name ?? 'Unknown site' }} / {{ $action->environment?->name ?? 'Unknown environment' }}
                                    </a>
                                </div>
                                @if ($action->message)
                                    <p class="text-xs text-slate-600 mt-1 ml-6 line-clamp-2">{{ $action->message }}</p>
                                @endif
                                <p class="text-xs text-slate-500 mt-1 ml-6">{{ $action->created_at->diffForHumans() }}</p>
                            </div>
                            <x-button :href="route('actions.show', [$action->site->slug, $action->id])" variant="ghost" size="sm" iconRight="lucide:arrow-right">View</x-button>
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-slate-100 px-5 py-3">
                {{ $actions->links() }}
            </div>
        @endif
    </x-card>
</x-app-layout>
