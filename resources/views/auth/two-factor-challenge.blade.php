<x-guest-layout title="Two-factor authentication" subtitle="Enter the 6-digit code from your authenticator app">
    <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="space-y-4" data-two-factor-code>
        @csrf
        <div>
            <label for="code" class="block text-sm font-medium text-slate-700 mb-1">Authentication code</label>
            <input id="code" name="code" type="text" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required
                autofocus
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-lg font-mono tracking-[0.4em] text-center">
        </div>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Verify</x-button>
    </form>

    <details class="mt-6 group" @if ($errors->has('recovery_code')) open @endif>
        <summary class="cursor-pointer list-none text-center text-sm font-semibold text-purple-700 hover:text-purple-900">
            Lost your phone? Use a recovery code
        </summary>
        <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="mt-4 space-y-4">
            @csrf
            <div>
                <label for="recovery_code" class="block text-sm font-medium text-slate-700 mb-1">Recovery code</label>
                <input id="recovery_code" name="recovery_code" type="text" autocomplete="off" placeholder="xxxxx-xxxxx"
                    class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm font-mono">
            </div>
            <x-button variant="secondary" class="w-full justify-center" icon="lucide:life-buoy">Use recovery code</x-button>
        </form>
    </details>

    <p class="mt-6 text-center text-sm text-slate-600">
        <a href="{{ route('login') }}" class="font-semibold text-purple-700 hover:text-purple-900">Back to sign in</a>
    </p>
</x-guest-layout>
