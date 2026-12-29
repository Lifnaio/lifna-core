{{-- What Lifna knows about one of your projects. It can't see your computer, so it says when it last heard from it. --}}
@php
    $state = $connection->connectionState();
    $verified = $state === \App\Enums\LocalConnectionState::Verified;
    $lastPull = $connections->lastTransfer($connection, 'pull');
    $lastPush = $connections->lastTransfer($connection, 'push');
    $facts = array_filter([
        'Environment' => $environmentName,
        'Branch' => $selectedEnvironment->branch,
        'May' => implode(', ', $connections->permissions($connection)),
        'Last heard from' => $connection->verified_at?->diffForHumans() ?? 'Never',
        'Last pull' => $lastPull?->created_at?->diffForHumans() ?? 'None yet',
        'Last push' => $lastPush?->created_at?->diffForHumans() ?? 'None yet',
        'Token expires' => $connection->expires_at?->format('j M Y'),
    ]);
@endphp
<x-lifna::card :title="$connection->name" :level="2" data-connection="{{ $state->value }}" data-connection-target="{{ $selectedEnvironment->slug }}">
    <x-slot:actions><x-lifna::badge :tone="$state->tone()">{{ $state->label() }}</x-lifna::badge></x-slot:actions>
    @if ($connection->failure_reason && !$verified)
        <x-lifna::alert tone="danger" :live="false" class="mb-4" title="Your project could not sign in">{{ $connection->failure_reason }}</x-lifna::alert>
    @endif
    <dl class="grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-4">
        @foreach ($facts as $fact => $value)
            <div class="min-w-0">
                <dt class="text-xs text-fg-muted">{{ $fact }}</dt>
                <dd class="break-words text-fg">{{ $value }}</dd>
            </div>
        @endforeach
    </dl>
    <p class="mt-4 border-t border-line pt-3 text-sm text-fg-muted" data-connection-next><span class="font-medium text-fg">Next:</span>
        {{ $connections->nextStep($connection, $selectedEnvironment) }}</p>
</x-lifna::card>
