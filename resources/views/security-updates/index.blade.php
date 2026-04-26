<x-app-layout title="Security Updates">
    <div class="max-w-4xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500 mb-2">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <span>Security Updates</span>
        </div>
        <div class="flex items-center justify-between">
            <h1 class="text-2xl font-bold text-gray-900">Security Updates</h1>
            <span class="text-sm text-gray-500">Automatic weekly checks included in your plan</span>
        </div>

        @if($runs->isEmpty())
        <div class="text-center py-12 bg-white rounded-xl border border-gray-200">
            <p class="text-gray-500 text-sm">No security update runs yet. Lifna checks weekly automatically.</p>
        </div>
        @else
        <div class="space-y-4">
            @foreach($runs as $run)
            <div class="bg-white rounded-xl border border-gray-200 p-5">
                <div class="flex items-start justify-between">
                    <div>
                        <div class="flex items-center gap-2 mb-1">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold
                                {{ $run->status === 'awaiting_approval' ? 'bg-yellow-100 text-yellow-800' : '' }}
                                {{ $run->status === 'merged' ? 'bg-green-100 text-green-800' : '' }}
                                {{ $run->status === 'rejected' ? 'bg-red-100 text-red-800' : '' }}
                                {{ $run->status === 'no_updates' ? 'bg-gray-100 text-gray-800' : '' }}
                                {{ !in_array($run->status, ['awaiting_approval','merged','rejected','no_updates']) ? 'bg-blue-100 text-blue-800' : '' }}
                            ">{{ ucfirst(str_replace('_', ' ', $run->status)) }}</span>
                            <span class="text-sm font-semibold text-gray-900">
                                {{ $run->packages->count() }} package(s) updated
                            </span>
                        </div>
                        <p class="text-xs text-gray-500">
                            {{ $run->created_at->format('d M Y H:i') }}
                            @if($run->branch_name)· branch: <code class="bg-gray-100 px-1 rounded">{{ $run->branch_name }}</code>@endif
                        </p>
                    </div>
                    <a href="{{ route('security-updates.show', [$site->slug, $run->id]) }}"
                       class="text-sm text-purple-600 hover:text-purple-800 font-medium">
                        View →
                    </a>
                </div>

                @if($run->packages->isNotEmpty())
                <div class="mt-3 flex flex-wrap gap-2">
                    @foreach($run->packages->take(4) as $pkg)
                    <span class="text-xs bg-gray-100 text-gray-700 px-2 py-1 rounded-full">
                        {{ $pkg->package_name }}
                        @if($pkg->current_version && $pkg->new_version)
                        {{ $pkg->current_version }} → {{ $pkg->new_version }}
                        @endif
                    </span>
                    @endforeach
                    @if($run->packages->count() > 4)
                    <span class="text-xs text-gray-500">+{{ $run->packages->count() - 4 }} more</span>
                    @endif
                </div>
                @endif

                @if($run->isPendingApproval())
                <div class="mt-4 flex gap-3">
                    <form method="POST" action="{{ route('security-updates.approve', [$site->slug, $run->id]) }}" class="inline">
                        @csrf
                        <button type="submit" class="px-4 py-2 bg-green-600 text-white text-sm rounded-lg hover:bg-green-700 font-medium transition-colors">
                            ✓ Approve &amp; deploy
                        </button>
                    </form>
                    <form method="POST" action="{{ route('security-updates.reject', [$site->slug, $run->id]) }}" class="inline">
                        @csrf
                        <button type="submit" class="px-4 py-2 border border-red-300 text-red-600 text-sm rounded-lg hover:bg-red-50 font-medium transition-colors">
                            ✗ Reject
                        </button>
                    </form>
                </div>
                @endif
            </div>
            @endforeach
        </div>
        {{ $runs->links() }}
        @endif
    </div>
</x-app-layout>
