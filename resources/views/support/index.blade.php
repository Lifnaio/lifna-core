<x-app-layout title="Help and support">
    <x-page-header title="Help and support" subtitle="Find an answer in the guides, or ask the Lifna team. Replies come by email and appear here.">
        <x-slot:actions>
            <x-button :href="route('docs.index')" variant="secondary" icon="lucide:book-open">Developer docs</x-button>
            <x-button :href="route('support.create')" icon="lucide:message-square-plus">Contact support</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="space-y-8">
        <div class="max-w-xl">
            @include('support.help._search', ['query' => ''])
        </div>

        <section aria-labelledby="tickets-heading">
            <h2 id="tickets-heading" class="mb-3 text-sm font-semibold text-fg">Your conversations</h2>
            @if ($tickets->isEmpty())
                <x-card>
                    <x-empty-state icon="lucide:life-buoy" title="No conversations yet"
                        description="Can't find your answer in the guides? Ask the Lifna team about billing, deploys, domains or anything else.">
                        <x-slot:action>
                            <x-button :href="route('support.create')" icon="lucide:message-square-plus">Contact support</x-button>
                        </x-slot:action>
                    </x-empty-state>
                </x-card>
            @else
                <x-lifna::table caption="Your support conversations" data-support-tickets>
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Subject</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Site</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Last reply</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($tickets as $ticket)
                            @php
                                [$statusLabel, $statusTone] = $ticket->customerStatus();
                                $reply = $ticket->latestReply;
                                $lastReply = $reply
                                    ? ($reply->is_staff ? 'Lifna Support' : ($reply->user_id === auth()->id() ? 'You' : $reply->user?->name ?? 'You')) .
                                        ' · ' .
                                        $reply->created_at->diffForHumans()
                                    : 'You · ' . $ticket->created_at->diffForHumans();
                            @endphp
                            <tr class="relative hover:bg-subtle">
                                <td data-primary class="px-4 py-3">
                                    <a href="{{ route('support.show', $ticket->id) }}"
                                        class="font-medium text-fg after:absolute after:inset-0">{{ $ticket->subject }}</a>
                                    <span class="mt-0.5 block font-mono text-xs text-fg-muted">{{ $ticket->reference }}</span>
                                </td>
                                <td data-label="Site" class="px-4 py-3">{{ $ticket->site->name ?? 'Not about one site' }}</td>
                                <td data-label="Status" class="px-4 py-3"><x-badge :tone="$statusTone">{{ $statusLabel }}</x-badge></td>
                                <td data-label="Last reply" class="px-4 py-3 text-fg-muted">{{ $lastReply }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
                <div class="mt-4">{{ $tickets->links() }}</div>
            @endif
        </section>

        <section id="help" aria-labelledby="help-heading" class="scroll-mt-6">
            <h2 id="help-heading" class="mb-3 text-sm font-semibold text-fg">Guides</h2>
            @include('support.help._categories')
        </section>
    </div>
</x-app-layout>
