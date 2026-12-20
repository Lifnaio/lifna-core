<x-app-layout title="Team invitation">
    <div class="mx-auto max-w-lg pt-8">
        <x-card>
            @if (!$invitation)
                <div class="text-center">
                    <iconify-icon icon="lucide:mail-x" class="text-4xl text-fg-subtle"></iconify-icon>
                    <h1 class="mt-3 text-lg font-semibold text-fg">This invitation has expired or was already used</h1>
                    <p class="mt-2 text-sm text-fg-muted">Ask the person who invited you to send a new one.</p>
                </div>
            @else
                <div class="text-center">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-xl bg-accent-soft ring-1 ring-accent-line">
                        <iconify-icon icon="lucide:users" class="text-2xl text-accent-fg"></iconify-icon>
                    </div>
                    <h1 class="mt-3 text-lg font-semibold text-fg">Join {{ $invitation->team->name }}</h1>
                    <p class="mt-2 text-sm text-fg-muted">
                        {{ $invitation->inviter?->name ?? 'A teammate' }} invited you as
                        <span class="font-medium text-fg">{{ $invitation->role->label() }}</span>:
                        {{ lcfirst($invitation->role->description()) }}.
                    </p>
                </div>

                @error('invitation')
                    <x-alert tone="danger" class="mt-4">{{ $message }}</x-alert>
                @enderror

                @if ($emailMatches)
                    <form method="POST" action="{{ route('team-invitations.accept', $token) }}" class="mt-6 flex justify-center">
                        @csrf
                        <x-button icon="lucide:check">Accept and join</x-button>
                    </form>
                @else
                    <p class="mt-6 rounded-lg bg-warning-soft px-4 py-3 text-sm text-warning-fg ring-1 ring-warning-line">
                        This invitation was sent to {{ $invitation->email }}, but you're signed in as {{ auth()->user()->email }}.
                        Sign in with that address to accept it.
                    </p>
                @endif
            @endif
        </x-card>
    </div>
</x-app-layout>
