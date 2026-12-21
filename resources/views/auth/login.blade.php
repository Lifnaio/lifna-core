<x-guest-layout title="Sign in to Lifna Cloud">
    @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
        <x-lifna::button :href="route('github.connect', ['return_to' => 'sites.index'])" variant="secondary" class="w-full"><x-lifna::brand-logo brand="github" size="sm" class="-ml-0.5" />
            Continue with GitHub
        </x-lifna::button>

        <div class="my-5 flex items-center gap-3 text-xs text-fg-subtle">
            <span class="h-px flex-1 bg-line"></span>
            <span>or with your email</span>
            <span class="h-px flex-1 bg-line"></span>
        </div>
    @endif

    <form method="POST" action="{{ route('login.post') }}" class="space-y-4">
        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" name="email" type="email" autocomplete="email" required :value="old('email')" :invalid="$errors->has('email')" />
        </div>

        <div>
            <div class="flex items-baseline justify-between gap-3">
                <x-lifna::label for="password">Password</x-lifna::label>
                <x-lifna::link :href="route('password.request')" class="text-xs">Forgotten it?</x-lifna::link>
            </div>
            <x-lifna::input id="password" name="password" type="password" autocomplete="current-password" required />
        </div>

        <x-lifna::checkbox name="remember" value="1" label="Keep me signed in on this device" />

        <x-lifna::button class="w-full">Sign in</x-lifna::button>
        @csrf
    </form>

    @if (\App\Services\Demo\DemoMode::registrationOpen())
        <x-slot:footer>
            New to Lifna?
            <x-lifna::link :href="route('register')">Create an account</x-lifna::link>
            or
            <x-lifna::link :href="route('interest.create')">register interest</x-lifna::link>
        </x-slot:footer>
    @else
        <x-slot:footer>
            {{ 'This is a preview. Sign in with one of the test accounts listed in its deploy log.' }}
        </x-slot:footer>
    @endif
</x-guest-layout>
