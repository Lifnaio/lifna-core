<x-app-layout title="Agency Discount Applications">
    <div class="max-w-4xl mx-auto space-y-6">
        <h1 class="text-2xl font-bold text-gray-900">Agency Discount Applications</h1>

        @foreach($applications as $app)
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <div class="flex items-start justify-between mb-4">
                <div>
                    <h2 class="text-base font-semibold text-gray-900">{{ $app->agency->name }}</h2>
                    <p class="text-sm text-gray-500">{{ $app->submittedBy->email ?? '—' }} · Applied {{ $app->created_at->format('d M Y') }}</p>
                    <p class="text-sm text-gray-700 mt-1">Active sites: <strong>{{ $app->active_site_count }}</strong></p>
                </div>
                <span class="text-xs bg-yellow-100 text-yellow-800 px-2 py-0.5 rounded-full font-semibold">Pending</span>
            </div>

            @if($app->notes)
            <div class="bg-gray-50 rounded-lg p-3 mb-4">
                <p class="text-sm text-gray-700">{{ $app->notes }}</p>
            </div>
            @endif

            <form method="POST" action="{{ route('admin.discount-applications.review', $app->id) }}" class="flex gap-3">
                @csrf
                <input type="text" name="admin_notes" placeholder="Admin notes (optional)" class="flex-1 rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                <button type="submit" name="decision" value="approved" class="px-4 py-2 bg-green-600 text-white text-sm rounded-lg hover:bg-green-700 font-medium">
                    Approve (10% discount)
                </button>
                <button type="submit" name="decision" value="rejected" class="px-4 py-2 border border-red-300 text-red-600 text-sm rounded-lg hover:bg-red-50 font-medium">
                    Reject
                </button>
            </form>
        </div>
        @endforeach

        @if($applications->isEmpty())
        <div class="text-center py-12 bg-white rounded-xl border border-gray-200">
            <p class="text-gray-500 text-sm">No pending discount applications.</p>
        </div>
        @endif

        {{ $applications->links() }}
    </div>
</x-app-layout>
