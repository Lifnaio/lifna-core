<x-guest-layout title="Two-factor authentication" subtitle="Enter the 6-digit code from your authenticator app">
    <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="space-y-4" data-two-factor-code>
        @csrf
        <div>
            <label for="code" class="block text-sm font-medium text-fg-muted mb-1">Authentication code</label>
            <x-two-factor-code-input autofocus />
        </div>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Verify</x-button>
    </form>

    <details class="mt-6 group" @if ($errors->has('recovery_code')) open @endif>
        <summary class="cursor-pointer list-none text-center text-sm font-semibold text-accent-fg hover:text-accent-fg">
            Lost your phone? Use a recovery code
        </summary>
        <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="mt-4 space-y-4">
            @csrf
            <div>
                <label for="recovery_code" class="block text-sm font-medium text-fg-muted mb-1">Recovery code</label>
                <input id="recovery_code" name="recovery_code" type="text" autocomplete="off" placeholder="xxxxx-xxxxx"
                    class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm font-mono">
            </div>
            <x-button variant="secondary" class="w-full justify-center" icon="lucide:life-buoy">Use recovery code</x-button>
        </form>
    </details>

    <p class="mt-6 text-center text-sm text-fg-muted">
        <a href="{{ route('login') }}" class="font-semibold text-accent-fg hover:text-accent-fg">Back to sign in</a>
    </p>
</x-guest-layout>
