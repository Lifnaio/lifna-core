<x-app-layout title="Support Tickets (Admin)">
    <div class="space-y-6">
        <h1 class="text-2xl font-bold text-gray-900">Support Tickets</h1>
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Ref</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">User</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Subject</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Type</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Status</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Priority</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Created</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($tickets as $ticket)
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-3 text-xs font-mono text-gray-600">{{ $ticket->reference }}</td>
                        <td class="px-6 py-3 text-sm text-gray-700">{{ $ticket->user->email ?? '—' }}</td>
                        <td class="px-6 py-3 text-sm text-gray-900">{{ Str::limit($ticket->subject, 40) }}</td>
                        <td class="px-6 py-3 text-xs text-gray-500">{{ str_replace('_', ' ', $ticket->type) }}</td>
                        <td class="px-6 py-3">
                            <span class="text-xs px-2 py-0.5 rounded-full font-medium
                                {{ $ticket->status === 'open' ? 'bg-blue-100 text-blue-800' : 'bg-gray-100 text-gray-700' }}">
                                {{ $ticket->status }}
                            </span>
                        </td>
                        <td class="px-6 py-3 text-xs text-gray-500">{{ $ticket->priority }}</td>
                        <td class="px-6 py-3 text-xs text-gray-500">{{ $ticket->created_at->format('d M') }}</td>
                        <td class="px-6 py-3">
                            <a href="{{ route('admin.support.show', $ticket->id) }}" class="text-sm text-purple-600 hover:underline">View</a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $tickets->links() }}
    </div>
</x-app-layout>
