<x-app-layout title="Support">
    <div class="max-w-3xl mx-auto space-y-6">
        <div class="flex items-center justify-between">
            <h1 class="text-2xl font-bold text-gray-900">Support tickets</h1>
            <a href="{{ route('support.create') }}"
               class="inline-flex items-center gap-2 px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                New ticket
            </a>
        </div>

        @if($tickets->isEmpty())
        <div class="text-center py-12 bg-white rounded-xl border border-gray-200">
            <p class="text-gray-500 text-sm">No support tickets yet.</p>
        </div>
        @else
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Ref</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Subject</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Created</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($tickets as $ticket)
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3 text-sm font-mono text-gray-600">{{ $ticket->reference }}</td>
                        <td class="px-6 py-3 text-sm text-gray-900">{{ $ticket->subject }}</td>
                        <td class="px-6 py-3">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                                {{ $ticket->status === 'open' ? 'bg-blue-100 text-blue-800' : '' }}
                                {{ $ticket->status === 'resolved' ? 'bg-green-100 text-green-800' : '' }}
                                {{ $ticket->status === 'closed' ? 'bg-gray-100 text-gray-800' : '' }}
                                {{ $ticket->status === 'in_progress' ? 'bg-yellow-100 text-yellow-800' : '' }}
                                {{ $ticket->status === 'waiting_user' ? 'bg-purple-100 text-purple-800' : '' }}
                            ">{{ ucfirst(str_replace('_', ' ', $ticket->status)) }}</span>
                        </td>
                        <td class="px-6 py-3 text-sm text-gray-500">{{ $ticket->created_at->diffForHumans() }}</td>
                        <td class="px-6 py-3 text-right">
                            <a href="{{ route('support.show', $ticket->id) }}" class="text-sm text-purple-600 hover:underline">View →</a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $tickets->links() }}
        @endif
    </div>
</x-app-layout>
