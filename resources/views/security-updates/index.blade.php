<x-app-layout title="Security Updates" :currentSite="$site">
    <x-page-header title="Security updates" icon="lucide:shield-check"
                   subtitle="Automatic weekly Composer checks. Review pending updates and approve to deploy."
                   :breadcrumbs="[
                        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
                        ['label' => 'Security updates'],
                   ]" />

    @if($runs->isEmpty())
    <x-card>
        <x-empty-state icon="lucide:shield-check" title="No security update runs yet"
                       description="Lifna checks weekly automatically. New runs appear here when packages have updates available." />
    </x-card>
    @else
    <div class="space-y-3">
        @foreach($runs as $run)
        @php
            $tone = match ($run->status) {
                'awaiting_approval' => 'warning',
                'merged' => 'success',
                'rejected' => 'danger',
                'no_updates' => 'neutral',
                default => 'info',
            };
        @endphp
        <x-card>
            <div class="flex items-start justify-between gap-4">
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2 flex-wrap mb-1">
                        <x-badge :tone="$tone">{{ ucfirst(str_replace('_', ' ', $run->status)) }}</x-badge>
                        <span class="text-sm font-semibold text-slate-900">{{ $run->packages->count() }} package{{ $run->packages->count() === 1 ? '' : 's' }} to update</span>
                    </div>
                    <p class="text-xs text-slate-500">
                        {{ $run->created_at->format('d M Y H:i') }}
                        @if($run->branch_name) · branch: <code class="bg-slate-100 px-1 rounded font-mono">{{ $run->branch_name }}</code>@endif
                    </p>

                    @if($run->packages->isNotEmpty())
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        @foreach($run->packages->take(4) as $pkg)
                        <x-badge tone="neutral">
                            <span class="font-mono">{{ $pkg->package_name }}</span>
                            @if($pkg->current_version && $pkg->new_version)
                            <span class="text-slate-500 ml-1">{{ $pkg->current_version }} → {{ $pkg->new_version }}</span>
                            @endif
                        </x-badge>
                        @endforeach
                        @if($run->packages->count() > 4)
                        <span class="text-xs text-slate-500 self-center">+{{ $run->packages->count() - 4 }} more</span>
                        @endif
                    </div>
                    @endif
                </div>

                <x-button variant="ghost" size="sm" :href="route('security-updates.show', [$site->slug, $run->id])" iconRight="lucide:arrow-right">View</x-button>
            </div>

            @if($run->isPendingApproval())
            <div class="mt-4 pt-4 border-t border-slate-100 flex gap-2">
                <form method="POST" action="{{ route('security-updates.approve', [$site->slug, $run->id]) }}">
                    @csrf
                    <x-button variant="primary" size="sm" icon="lucide:check">Approve &amp; deploy</x-button>
                </form>
                <form method="POST" action="{{ route('security-updates.reject', [$site->slug, $run->id]) }}">
                    @csrf
                    <x-button variant="secondary" size="sm" icon="lucide:x">Reject</x-button>
                </form>
            </div>
            @endif
        </x-card>
        @endforeach
    </div>
    <div class="mt-4">{{ $runs->links() }}</div>
    @endif
</x-app-layout>
