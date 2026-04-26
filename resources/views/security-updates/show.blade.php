<x-app-layout title="Security Update Run">
    <div class="max-w-4xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('sites.show', $site->slug) }}" class="hover:text-gray-900">{{ $site->name }}</a>
            <span>›</span>
            <a href="{{ route('security-updates.index', $site->slug) }}" class="hover:text-gray-900">Security Updates</a>
            <span>›</span>
            <span>#{{ $run->id }}</span>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <div class="flex items-start justify-between mb-6">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">Security Update Run #{{ $run->id }}</h1>
                    <p class="text-sm text-gray-500 mt-1">{{ $run->created_at->format('d M Y H:i') }}</p>
                </div>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-semibold
                    {{ $run->status === 'awaiting_approval' ? 'bg-yellow-100 text-yellow-800' : '' }}
                    {{ $run->status === 'merged' ? 'bg-green-100 text-green-800' : '' }}
                    {{ $run->status === 'rejected' ? 'bg-red-100 text-red-800' : '' }}
                    {{ $run->status === 'no_updates' ? 'bg-gray-100 text-gray-800' : '' }}
                    {{ !in_array($run->status, ['awaiting_approval','merged','rejected','no_updates']) ? 'bg-blue-100 text-blue-800' : '' }}
                ">{{ ucfirst(str_replace('_', ' ', $run->status)) }}</span>
            </div>

            {{-- Packages --}}
            @if($run->packages->isNotEmpty())
            <div class="mb-6">
                <h2 class="text-sm font-semibold text-gray-900 mb-3">Updated packages</h2>
                <div class="overflow-hidden rounded-lg border border-gray-200">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">Package</th>
                                <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">Type</th>
                                <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">From</th>
                                <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">To</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 bg-white">
                            @foreach($run->packages as $pkg)
                            <tr>
                                <td class="px-4 py-2">
                                    <div class="flex items-center gap-2">
                                        <code class="text-sm font-medium text-gray-900">{{ $pkg->package_name }}</code>
                                        @if($pkg->is_security_update)
                                        <span class="text-xs bg-red-100 text-red-700 px-1.5 py-0.5 rounded-full font-semibold">Security</span>
                                        @endif
                                    </div>
                                    @if($pkg->advisory_url)
                                    <a href="{{ $pkg->advisory_url }}" target="_blank" class="text-xs text-purple-600 hover:underline">View advisory</a>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-sm text-gray-600">{{ ucfirst($pkg->package_type) }}</td>
                                <td class="px-4 py-2 text-sm text-gray-500">{{ $pkg->current_version ?? '—' }}</td>
                                <td class="px-4 py-2 text-sm text-green-700 font-medium">{{ $pkg->new_version ?? '—' }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @endif

            {{-- Approval --}}
            @if($run->approval)
            <div class="mb-6 p-4 bg-gray-50 rounded-lg">
                <h2 class="text-sm font-semibold text-gray-900 mb-2">Review</h2>
                <p class="text-sm text-gray-700">
                    Decision: <strong>{{ ucfirst($run->approval->decision) }}</strong>
                    @if($run->approval->reviewer) by {{ $run->approval->reviewer->name }}@endif
                    @if($run->approval->decided_at) on {{ $run->approval->decided_at->format('d M Y H:i') }}@endif
                </p>
                @if($run->approval->notes)
                <p class="text-sm text-gray-600 mt-1">Notes: {{ $run->approval->notes }}</p>
                @endif
            </div>
            @endif

            {{-- Approval actions --}}
            @if($run->isPendingApproval())
            <div class="mb-6 p-4 bg-yellow-50 border border-yellow-200 rounded-lg">
                <h2 class="text-sm font-semibold text-yellow-900 mb-3">Action required</h2>
                <p class="text-sm text-yellow-800 mb-4">These security updates have been tested on a preview environment and are ready to deploy to your live site.</p>
                <div class="flex gap-3">
                    <form method="POST" action="{{ route('security-updates.approve', [$site->slug, $run->id]) }}" class="flex-1">
                        @csrf
                        <input type="hidden" name="notes" value="">
                        <button type="submit" class="w-full py-2.5 bg-green-600 text-white text-sm rounded-lg hover:bg-green-700 font-semibold transition-colors">
                            ✓ Approve and deploy to live
                        </button>
                    </form>
                    <form method="POST" action="{{ route('security-updates.reject', [$site->slug, $run->id]) }}" class="flex-1">
                        @csrf
                        <button type="submit" class="w-full py-2.5 border border-red-300 text-red-600 text-sm rounded-lg hover:bg-red-50 font-semibold transition-colors">
                            ✗ Reject this update
                        </button>
                    </form>
                </div>
            </div>
            @endif

            {{-- Log --}}
            @if($run->log)
            <div>
                <h2 class="text-sm font-semibold text-gray-900 mb-3">Log</h2>
                <pre class="bg-gray-900 text-green-400 text-xs rounded-lg p-4 overflow-x-auto whitespace-pre-wrap font-mono leading-5 max-h-80 overflow-y-auto">{{ $run->log }}</pre>
            </div>
            @endif
        </div>
    </div>
</x-app-layout>
