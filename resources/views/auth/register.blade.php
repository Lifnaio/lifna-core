<x-guest-layout title="Create your Lifna account" :subtitle="config('lifna.github.client_id') && config('lifna.github.client_secret')
    ? 'Start with GitHub or your email address'
    : 'Start with your email address'">
    @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
        <x-button :href="route('github.connect', ['return_to' => 'sites.index'])" variant="secondary" icon="lucide:github" class="w-full justify-center">
            Continue with GitHub
        </x-button>

        <div class="my-5 flex items-center gap-3 text-xs font-semibold uppercase text-fg-subtle">
            <span class="h-px flex-1 bg-subtle-active"></span>
            <span>Or with email</span>
            <span class="h-px flex-1 bg-subtle-active"></span>
        </div>
    @endif

    <form method="POST" action="{{ route('register.post') }}" class="space-y-4">
        @csrf
        <div>
            <label for="name" class="block text-sm font-medium text-fg-muted mb-1">Your name</label>
            <input id="name" name="name" type="text" autocomplete="name" required value="{{ old('name') }}"
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <div>
            <label for="email" class="block text-sm font-medium text-fg-muted mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <label class="flex items-start gap-2 text-sm">
            <input type="checkbox" name="terms_accepted" value="1" required @checked(old('terms_accepted'))
                class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
            <span class="text-fg-muted">
                I agree to the
                <a href="{{ route('terms') }}" target="_blank" class="font-semibold text-accent-fg hover:text-accent-fg">Terms of Service</a>
                and have read the
                <a href="{{ route('privacy') }}" target="_blank" class="font-semibold text-accent-fg hover:text-accent-fg">Privacy Policy</a>.
            </span>
        </label>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:mail">Email me a sign-up link</x-button>
        <p class="text-xs leading-5 text-fg-muted text-center">We'll send a link to confirm your email address. You choose a password after that.</p>
    </form>

    <p class="mt-6 text-center text-sm text-fg-muted">
        Already have an account?
        <a href="{{ route('login') }}" class="font-semibold text-accent-fg hover:text-accent-fg">Sign in</a>
    </p>
</x-guest-layout>
