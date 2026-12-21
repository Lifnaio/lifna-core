<x-guest-layout title="Register interest" subtitle="Tell us a little about what you want to host with Lifna.">
    <form method="POST" action="{{ route('interest.store') }}" class="space-y-4">

        <div>
            <x-lifna::label for="name">Name</x-lifna::label>
            <x-lifna::input id="name" name="name" autocomplete="name" required :value="old('name')" :invalid="$errors->has('name')" />
        </div>

        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" name="email" type="email" autocomplete="email" required :value="old('email')" :invalid="$errors->has('email')" />
        </div>

        <div>
            <x-lifna::label for="company" :optional="true">Company</x-lifna::label>
            <x-lifna::input id="company" name="company" autocomplete="organization" :value="old('company')" />
        </div>

        <div>
            <x-lifna::label for="account_type">I am interested as</x-lifna::label>
            <x-lifna::select id="account_type" name="account_type" required :invalid="$errors->has('account_type')">
                <option value="">Select one</option>
                <option value="customer" @selected(old('account_type') === 'customer')>A site owner</option>
                <option value="agency" @selected(old('account_type') === 'agency')>An agency</option>
                <option value="not_sure" @selected(old('account_type') === 'not_sure')>Not sure yet</option>
            </x-lifna::select>
        </div>

        <div>
            <x-lifna::label for="message" :optional="true">What are you hoping Lifna helps with?</x-lifna::label>
            <x-lifna::textarea id="message" name="message" rows="4">{{ old('message') }}</x-lifna::textarea>
        </div>

        <x-lifna::button class="w-full">Register interest</x-lifna::button>
        @csrf
    </form>

    <x-slot:footer>
        Already have an account?
        <x-lifna::link :href="route('login')">Sign in</x-lifna::link>
    </x-slot:footer>
</x-guest-layout>
