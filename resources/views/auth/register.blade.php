<x-guest-layout title="Create your account" subtitle="You see what each server and site costs before anything is created.">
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

    <form method="POST" action="{{ route('register.post') }}" class="space-y-4">
        @foreach ($preferences as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <div>
            <x-lifna::label for="name">Your name</x-lifna::label>
            <x-lifna::input id="name" name="name" autocomplete="name" required :value="old('name')" :invalid="$errors->has('name')" />
        </div>

        <div>
            <x-lifna::label for="email">Email address</x-lifna::label>
            <x-lifna::input id="email" name="email" type="email" autocomplete="email" required :value="old('email')" :invalid="$errors->has('email')"
                hint="We send a link to confirm it. You choose a password after that." />
        </div>

        <label class="flex items-start gap-2.5 text-sm text-fg">
            <input type="checkbox" name="terms_accepted" value="1" required @checked(old('terms_accepted'))
                class="mt-0.5 h-4 w-4 flex-shrink-0 rounded-[4px] border-line-control bg-surface text-accent focus:ring-2 focus:ring-accent/25 focus:ring-offset-0">
            <span>I agree to the <x-lifna::link :href="route('terms')" :external="true">terms</x-lifna::link> and have read the
                <x-lifna::link :href="route('privacy')" :external="true">privacy policy</x-lifna::link>.</span>
        </label>

        <x-lifna::button class="w-full">Email me a sign-up link</x-lifna::button>
        @csrf
    </form>

    <x-slot:footer>
        Already have an account?
        <x-lifna::link :href="route('login')">Sign in</x-lifna::link>
    </x-slot:footer>
</x-guest-layout>
