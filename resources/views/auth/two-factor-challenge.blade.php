<x-guest-layout title="Enter your code" subtitle="From the authenticator app on your phone.">
    <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="space-y-4" data-two-factor-code>
        <div>
            <x-lifna::label for="code">Authentication code</x-lifna::label>
            <x-lifna::code-input autofocus required :invalid="$errors->has('code')" />
        </div>

        <x-lifna::button class="w-full">Continue</x-lifna::button>
        @csrf
    </form>

    <details class="mt-5 border-t border-line pt-4" @if ($errors->has('recovery_code')) open @endif>
        <summary class="cursor-pointer text-center text-fg-muted marker:text-fg-subtle">
            Lost your phone? <span class="text-accent-fg underline decoration-accent-fg/40 underline-offset-[3px]">Use a recovery code</span>
        </summary>
        <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="mt-4 space-y-4">
            <div>
                <x-lifna::label for="recovery_code">Recovery code</x-lifna::label>
                <x-lifna::input id="recovery_code" name="recovery_code" autocomplete="off" placeholder="xxxxx-xxxxx" class="font-mono" :invalid="$errors->has('recovery_code')" />
            </div>
            <x-lifna::button variant="secondary" class="w-full">Use recovery code</x-lifna::button>
            @csrf
        </form>
    </details>

    <x-slot:footer>
        <x-lifna::link :href="route('login')">Back to sign in</x-lifna::link>
    </x-slot:footer>
</x-guest-layout>
