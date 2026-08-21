<x-app-layout title="Security Updates">
    <x-page-header title="Security updates" subtitle="Updates waiting for approval across your sites." icon="lucide:shield-check">
        <x-slot:actions>
            <x-button :href="route('dashboard')" variant="secondary" icon="lucide:arrow-left">Dashboard</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card padding="p-0">
        @if ($runs->isEmpty())
            <x-empty-state icon="lucide:shield-check" title="Security updates are up to date" description="No site updates are waiting for approval." />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($runs as $run)
                    @php
                        $securityPackageCount = $run->packages->where('is_security_update', true)->count();
                        $securityPackageLabel = $securityPackageCount . ' security package' . ($securityPackageCount === 1 ? '' : 's');
                    @endphp
                    <li class="px-5 py-4">
                        <div class="flex items-start justify-between gap-4">
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <iconify-icon icon="lucide:shield-alert" class="text-amber-600 text-base flex-shrink-0"></iconify-icon>
                                    <a href="{{ route('security-updates.show', [$run->site->slug, $run->id]) }}"
                                        class="font-semibold text-sm text-slate-900 truncate hover:text-purple-700 focus:outline-none focus:ring-2 focus:ring-purple-500/30 rounded">
                                        {{ $run->site?->name ?? 'Unknown site' }}
                                    </a>
                                </div>
                                <p class="text-xs text-slate-600 mt-1 ml-6">
                                    {{ $securityPackageLabel }}
                                    awaiting approval{{ $run->updateEnvironment ? ' on ' . $run->updateEnvironment->name : '' }}.
                                </p>
                                <p class="text-xs text-slate-500 mt-1 ml-6">{{ $run->created_at->diffForHumans() }}</p>
                            </div>
                            <x-button :href="route('security-updates.show', [$run->site->slug, $run->id])" variant="ghost" size="sm" iconRight="lucide:arrow-right">Review</x-button>
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-slate-100 px-5 py-3">
                {{ $runs->links() }}
            </div>
        @endif
    </x-card>
</x-app-layout>
