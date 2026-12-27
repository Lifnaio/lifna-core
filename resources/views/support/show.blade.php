@php
    [$statusLabel, $statusTone] = $ticket->customerStatus();
@endphp
<x-app-layout :title="$ticket->subject">
    <x-page-header :title="$ticket->subject" :breadcrumbs="[['label' => 'Help and support', 'url' => route('support.index')], ['label' => $ticket->reference]]">
        <x-slot:meta>
            <x-badge :tone="$statusTone">{{ $statusLabel }}</x-badge>
            @if ($ticket->site)
                <span>{{ $ticket->site->name }}</span>
            @endif
            <span class="font-mono text-xs">{{ $ticket->reference }}</span>
            <span>Opened {{ $ticket->created_at->diffForHumans() }} by {{ $ticket->user->name }}</span>
        </x-slot:meta>
    </x-page-header>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <div class="min-w-0 space-y-4">
            <ol class="space-y-4" aria-label="Messages" data-ticket-messages>
                <li class="rounded-card border border-line bg-surface p-4">
                    <p class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                        <span class="font-medium text-fg">{{ $ticket->user->name }}</span>
                        <span class="text-xs text-fg-muted">{{ $ticket->created_at->format('j M, H:i') }}</span>
                    </p>
                    <p class="mt-2 whitespace-pre-line text-sm text-fg">{{ $ticket->message }}</p>
                </li>
                @foreach ($ticket->replies as $reply)
                    <li @class([
                        'rounded-card border p-4',
                        'border-accent-line bg-accent-soft/40' => $reply->is_staff,
                        'border-line bg-surface' => !$reply->is_staff,
                    ])>
                        <p class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                            <span class="flex items-center gap-2 font-medium text-fg">
                                {{ $reply->is_staff ? 'Lifna Support' : $reply->user->name }}
                                @if ($reply->is_staff)
                                    <x-badge tone="accent">Lifna</x-badge>
                                @endif
                            </span>
                            <span class="text-xs text-fg-muted">{{ $reply->created_at->diffForHumans() }}</span>
                        </p>
                        <p class="mt-2 whitespace-pre-line text-sm text-fg">{{ $reply->message }}</p>
                    </li>
                @endforeach
            </ol>

            @if ($ticket->isOpen())
                <form method="POST" action="{{ route('support.reply', $ticket->id) }}" class="space-y-3 rounded-card border border-line bg-surface p-4">
                    <x-lifna::label for="reply">Reply</x-lifna::label>
                    <x-lifna::textarea id="reply" name="message" rows="4" required :error="$errors->get('message')" />
                    <div class="flex justify-end">
                        <x-button type="submit" icon="lucide:send">Send reply</x-button>
                    </div>
                    @csrf
                </form>
            @else
                <p class="rounded-card border border-line bg-surface p-4 text-sm text-fg-muted">
                    This conversation is {{ Str::lower($statusLabel) }}. To ask something new, <x-lifna::link :href="route('support.create', ['site_id' => $ticket->site_id])">contact
                        support</x-lifna::link>.
                </p>
            @endif
        </div>

        <aside class="space-y-3 text-sm">
            <x-card>
                <h2 class="text-sm font-semibold text-fg">About this conversation</h2>
                <dl class="mt-2 space-y-1.5">
                    <div class="flex justify-between gap-2">
                        <dt class="text-fg-muted">Type</dt>
                        <dd class="text-right">{{ $ticket->typeLabel() }}</dd>
                    </div>
                    @if ($ticket->site)
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Site</dt>
                            <dd class="text-right"><x-lifna::link :href="route('sites.show', $ticket->site->slug)">{{ $ticket->site->name }}</x-lifna::link></dd>
                        </div>
                    @endif
                    @if ($ticket->site && $ticket->environment)
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Environment</dt>
                            <dd class="text-right"><x-lifna::link :href="route('environments.show', [$ticket->site->slug, $ticket->environment->slug])">{{ $ticket->environment->name }}</x-lifna::link></dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Branch</dt>
                            <dd class="truncate font-mono text-xs">{{ $ticket->environment->branch }}</dd>
                        </div>
                    @endif
                </dl>
            </x-card>
            @if ($ticket->site && $ticket->isOpen())
                @can('manageSupportAccess', $ticket->site)
                    <x-card>
                        <h2 class="text-sm font-semibold text-fg">Support access</h2>
                        <p class="mt-1 text-fg-muted">Lifna can't open {{ $ticket->site->name }} unless you allow it.</p>
                        <p class="mt-2"><x-lifna::link :href="route('sites.support-access', $ticket->site->slug)">Manage support access</x-lifna::link></p>
                    </x-card>
                @endcan
            @endif
        </aside>
    </div>
</x-app-layout>
