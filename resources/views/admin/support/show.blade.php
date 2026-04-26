<x-app-layout :title="'Ticket: ' . $ticket->reference">
    <div class="max-w-3xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('admin.support.index') }}" class="hover:text-gray-900">Support</a>
            <span>›</span>
            <span>{{ $ticket->reference }}</span>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <h1 class="text-xl font-bold text-gray-900 mb-1">{{ $ticket->subject }}</h1>
            <p class="text-sm text-gray-500">{{ $ticket->reference }} · {{ $ticket->user->email ?? '—' }} · {{ $ticket->created_at->format('d M Y') }}</p>

            <div class="bg-gray-50 rounded-lg p-4 my-6">
                <p class="text-sm text-gray-700 whitespace-pre-line">{{ $ticket->message }}</p>
            </div>

            @foreach($ticket->replies as $reply)
            <div class="flex gap-3 mb-4 {{ $reply->is_staff ? 'flex-row-reverse' : '' }}">
                <div class="w-8 h-8 rounded-full {{ $reply->is_staff ? 'bg-purple-100' : 'bg-gray-100' }} flex items-center justify-center flex-shrink-0">
                    <span class="text-xs font-semibold {{ $reply->is_staff ? 'text-purple-700' : 'text-gray-700' }}">{{ substr($reply->user->name, 0, 1) }}</span>
                </div>
                <div class="flex-1">
                    <p class="text-xs text-gray-500 mb-1"><strong>{{ $reply->is_staff ? 'Support (Staff)' : $reply->user->name }}</strong> · {{ $reply->created_at->diffForHumans() }}</p>
                    <div class="rounded-lg px-4 py-3 {{ $reply->is_staff ? 'bg-purple-50 text-purple-900' : 'bg-gray-50 text-gray-800' }}">
                        <p class="text-sm whitespace-pre-line">{{ $reply->message }}</p>
                    </div>
                </div>
            </div>
            @endforeach

            <form method="POST" action="{{ route('admin.support.reply', $ticket->id) }}" class="mt-6 pt-6 border-t border-gray-100 space-y-4">
                @csrf
                <textarea name="message" rows="4" required placeholder="Admin reply..."
                          class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm"></textarea>
                <div class="flex items-center gap-4">
                    <select name="status" class="rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm">
                        <option value="open" {{ $ticket->status === 'open' ? 'selected' : '' }}>Open</option>
                        <option value="in_progress" {{ $ticket->status === 'in_progress' ? 'selected' : '' }}>In Progress</option>
                        <option value="waiting_user" {{ $ticket->status === 'waiting_user' ? 'selected' : '' }}>Waiting User</option>
                        <option value="resolved" {{ $ticket->status === 'resolved' ? 'selected' : '' }}>Resolved</option>
                        <option value="closed" {{ $ticket->status === 'closed' ? 'selected' : '' }}>Closed</option>
                    </select>
                    <button type="submit" class="px-6 py-2.5 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700">
                        Send reply
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
