@php
    [$statusLabel, $statusTone] = $ticket->queueStatus();
    $priorityTone = match ($ticket->priority) {
        'urgent' => 'danger',
        'high' => 'warning',
        default => 'neutral',
    };
    $nextStatus = in_array($ticket->status, \App\Models\SupportTicket::QUEUES['lifna'], true) ? 'waiting_user' : $ticket->status;
    $customer = $ticket->user;
@endphp
<x-app-layout :title="$ticket->subject">
    <x-page-header :title="$ticket->subject" :breadcrumbs="[['label' => 'Support queue', 'url' => route('admin.support.index')], ['label' => $ticket->reference]]">
        <x-slot:meta>
            <x-badge :tone="$statusTone">{{ $statusLabel }}</x-badge>
            <x-badge :tone="$priorityTone">{{ ucfirst((string) $ticket->priority) }}</x-badge>
            @if ($ticket->site)
                <span>{{ $ticket->site->name }}</span>
            @endif
            <span class="font-mono text-xs">{{ $ticket->reference }}</span>
            <span>Opened {{ $ticket->created_at->diffForHumans() }}</span>
        </x-slot:meta>
    </x-page-header>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <div class="min-w-0 space-y-4">
            <ol class="space-y-4" aria-label="Messages" data-ticket-messages>
                <li class="rounded-card border border-line bg-surface p-4">
                    <p class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                        <span class="font-medium text-fg">{{ $customer->name ?? 'Deleted account' }}</span>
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
                                {{ $reply->user->name ?? 'Deleted account' }}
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

            <form method="POST" action="{{ route('admin.support.reply', $ticket->id) }}" class="space-y-3 rounded-card border border-line bg-surface p-4">
                <x-lifna::label for="reply">Reply to {{ $customer->name ?? 'the customer' }}</x-lifna::label>
                <x-lifna::textarea id="reply" name="message" rows="5" required :error="$errors->get('message')" />
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <x-lifna::label for="status">After sending, set status to</x-lifna::label>
                        <x-lifna::select id="status" name="status" class="!w-auto" :error="$errors->get('status')">
                            @foreach (['open' => 'Waiting for Lifna', 'in_progress' => 'In progress', 'waiting_user' => 'Waiting for customer', 'resolved' => 'Resolved', 'closed' => 'Closed'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('status', $nextStatus) === $value)>{{ $label }}</option>
                            @endforeach
                        </x-lifna::select>
                    </div>
                    <x-button type="submit" icon="lucide:send">Send reply</x-button>
                </div>
                @csrf
            </form>
        </div>

        <aside class="space-y-3 text-sm">
            <x-card>
                <h2 class="text-sm font-semibold text-fg">Customer</h2>
                <dl class="mt-2 space-y-1.5">
                    <div class="flex justify-between gap-2">
                        <dt class="text-fg-muted">Account</dt>
                        <dd class="min-w-0 truncate text-right">{{ $customer->email ?? 'Deleted' }}</dd>
                    </div>
                    <div class="flex justify-between gap-2">
                        <dt class="text-fg-muted">Type</dt>
                        <dd class="text-right">{{ $ticket->typeLabel() }}</dd>
                    </div>
                    @if ($ticket->site)
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Site</dt>
                            <dd class="text-right"><x-lifna::link :href="route('admin.sites.show', $ticket->site)">{{ $ticket->site->name }}</x-lifna::link></dd>
                        </div>
                    @endif
                    @if ($ticket->site)
                        <div class="flex justify-between gap-2" data-ticket-access>
                            <dt class="text-fg-muted">Site access</dt>
                            <dd class="text-right">{{ $siteAccess ? 'Allowed until ' . $siteAccess->expires_at->format('j M, H:i T') : 'Not allowed' }}</dd>
                        </div>
                    @endif
                    @if ($ticket->site && $ticket->environment)
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Environment</dt>
                            <dd class="text-right">{{ $ticket->environment->name }}</dd>
                        </div>
                    @endif
                    @if ($ticket->assignedTo)
                        <div class="flex justify-between gap-2">
                            <dt class="text-fg-muted">Assigned to</dt>
                            <dd class="text-right">{{ $ticket->assignedTo->name }}</dd>
                        </div>
                    @endif
                </dl>
            </x-card>
        </aside>
    </div>
</x-app-layout>
