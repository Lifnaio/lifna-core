<x-guest-layout title="Choose a new password" subtitle="This link can only be used once.">
    <form method="POST" action="{{ route('password.store') }}" class="space-y-4">

        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" name="email" type="email" autocomplete="email" required :value="old('email', $email)" :invalid="$errors->has('email')" />
        </div>

        <div>
            <x-lifna::label for="password">New password</x-lifna::label>
            <x-lifna::input id="password" name="password" type="password" autocomplete="new-password" required :invalid="$errors->has('password')" />
            <x-password-strength for="password" />
        </div>

        <div>
            <x-lifna::label for="password_confirmation">Type it again</x-lifna::label>
            <x-lifna::input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required />
        </div>

        <x-lifna::button class="w-full">Reset password</x-lifna::button>
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
    </form>
</x-guest-layout>
