<x-guest-layout title="Reset your password" subtitle="We email you a link that works once.">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" name="email" type="email" autocomplete="email" required :value="old('email')" :invalid="$errors->has('email')" />
        </div>

        <x-lifna::button class="w-full">Send reset link</x-lifna::button>
        @csrf
    </form>

    <x-slot:footer>
        Remembered it?
        <x-lifna::link :href="route('login')">Back to sign in</x-lifna::link>
    </x-slot:footer>
</x-guest-layout>
