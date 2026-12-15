<x-app-layout title="Team invitation">
    <div class="mx-auto max-w-lg pt-8">
        <x-card>
            @if (!$invitation)
                <div class="text-center">
                    <iconify-icon icon="lucide:mail-x" class="text-4xl text-slate-400"></iconify-icon>
                    <h1 class="mt-3 text-lg font-semibold text-slate-900">This invitation has expired or was already used</h1>
                    <p class="mt-2 text-sm text-slate-600">Ask the person who invited you to send a new one.</p>
                </div>
            @else
                <div class="text-center">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-xl bg-purple-100 ring-1 ring-purple-200">
                        <iconify-icon icon="lucide:users" class="text-2xl text-purple-700"></iconify-icon>
                    </div>
                    <h1 class="mt-3 text-lg font-semibold text-slate-900">Join {{ $invitation->team->name }}</h1>
                    <p class="mt-2 text-sm text-slate-600">
                        {{ $invitation->inviter?->name ?? 'A teammate' }} invited you as
                        <span class="font-medium text-slate-900">{{ $invitation->role->label() }}</span>:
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
                    <p class="mt-6 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200">
                        This invitation was sent to {{ $invitation->email }}, but you're signed in as {{ auth()->user()->email }}.
                        Sign in with that address to accept it.
                    </p>
                @endif
            @endif
        </x-card>
    </div>
</x-app-layout>
