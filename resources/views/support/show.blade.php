<x-app-layout :title="$ticket->reference">
    <div class="max-w-3xl mx-auto space-y-6">
        <div class="flex items-center gap-3 text-sm text-gray-500">
            <a href="{{ route('support.index') }}" class="hover:text-gray-900">Support</a>
            <span>›</span>
            <span>{{ $ticket->reference }}</span>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <div class="flex items-start justify-between mb-4">
                <div>
                    <h1 class="text-xl font-bold text-gray-900">{{ $ticket->subject }}</h1>
                    <p class="text-sm text-gray-500 mt-1">{{ $ticket->reference }} · {{ ucfirst(str_replace('_', ' ', $ticket->type)) }} · {{ $ticket->created_at->format('d M Y H:i') }}</p>
                </div>
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold
                    {{ $ticket->status === 'open' ? 'bg-blue-100 text-blue-800' : '' }}
                    {{ $ticket->status === 'resolved' ? 'bg-green-100 text-green-800' : '' }}
                    {{ in_array($ticket->status, ['closed','waiting_user','in_progress']) ? 'bg-gray-100 text-gray-800' : '' }}
                ">{{ ucfirst(str_replace('_', ' ', $ticket->status)) }}</span>
            </div>

            @if($ticket->site || $ticket->environment)
            <div class="bg-purple-50 border border-purple-100 rounded-lg p-3 mb-4 text-xs text-purple-900 flex flex-wrap gap-x-4 gap-y-1">
                @if($ticket->site)
                <span>Site: <a href="{{ route('sites.show', $ticket->site->slug) }}" class="font-medium underline">{{ $ticket->site->name }}</a></span>
                @endif
                @if($ticket->environment)
                <span>Env: <a href="{{ route('environments.show', [$ticket->site->slug, $ticket->environment->slug]) }}" class="font-medium underline">{{ $ticket->environment->name }}</a></span>
                <span>Branch: <code class="bg-purple-100 px-1 rounded">{{ $ticket->environment->branch }}</code></span>
                <span>URL: <a href="{{ $ticket->environment->url }}" target="_blank" class="underline">{{ $ticket->environment->url }}</a></span>
                @endif
            </div>
            @endif

            {{-- Original message --}}
            <div class="bg-gray-50 rounded-lg p-4 mb-6">
                <p class="text-sm text-gray-700 whitespace-pre-line">{{ $ticket->message }}</p>
            </div>

            {{-- Replies --}}
            @foreach($ticket->replies as $reply)
            <div class="flex gap-3 mb-4 {{ $reply->is_staff ? 'flex-row-reverse' : '' }}">
                <div class="w-8 h-8 rounded-full {{ $reply->is_staff ? 'bg-purple-100' : 'bg-gray-100' }} flex items-center justify-center flex-shrink-0">
                    <span class="text-xs font-semibold {{ $reply->is_staff ? 'text-purple-700' : 'text-gray-700' }}">
                        {{ substr($reply->user->name, 0, 1) }}
                    </span>
                </div>
                <div class="flex-1 {{ $reply->is_staff ? 'text-right' : '' }}">
                    <p class="text-xs text-gray-500 mb-1">
                        <strong>{{ $reply->is_staff ? 'Lifna Support' : $reply->user->name }}</strong>
                        · {{ $reply->created_at->diffForHumans() }}
                    </p>
                    <div class="inline-block rounded-lg px-4 py-3 {{ $reply->is_staff ? 'bg-purple-50 text-purple-900' : 'bg-gray-50 text-gray-800' }}">
                        <p class="text-sm whitespace-pre-line">{{ $reply->message }}</p>
                    </div>
                </div>
            </div>
            @endforeach

            {{-- Reply form --}}
            @if($ticket->isOpen())
            <form method="POST" action="{{ route('support.reply', $ticket->id) }}" class="mt-6 pt-6 border-t border-gray-100">
                @csrf
                <textarea name="message" rows="4" required placeholder="Write your reply..."
                          class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-purple-500 focus:ring-purple-500 text-sm mb-3"></textarea>
                <button type="submit" class="px-6 py-2.5 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                    Send reply
                </button>
            </form>
            @endif
        </div>
    </div>
</x-app-layout>
