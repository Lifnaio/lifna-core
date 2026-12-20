<x-guest-layout title="Sign in to Lifna" subtitle="Welcome back">
    @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
        <x-button :href="route('github.connect', ['return_to' => 'sites.index'])" variant="secondary" icon="lucide:github" class="w-full justify-center">
            Continue with GitHub
        </x-button>

        <div class="my-5 flex items-center gap-3 text-xs font-semibold uppercase text-fg-subtle">
            <span class="h-px flex-1 bg-subtle-active"></span>
            <span>Email</span>
            <span class="h-px flex-1 bg-subtle-active"></span>
        </div>
    @endif

    <form method="POST" action="{{ route('login.post') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-fg-muted mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <div>
            <div class="mb-1 flex items-center justify-between gap-3">
                <label for="password" class="block text-sm font-medium text-fg-muted">Password</label>
                <a href="{{ route('password.request') }}" class="text-xs font-semibold text-accent-fg hover:text-accent-fg">Reset password</a>
            </div>
            <input id="password" name="password" type="password" autocomplete="current-password" required
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="remember" class="rounded border-line-control text-accent-fg focus:ring-accent">
            <span class="text-fg-muted">Remember me</span>
        </label>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Sign in</x-button>
    </form>

    <p class="mt-6 text-center text-sm text-fg-muted">
        Lifna is in early access.
        <a href="{{ route('register') }}" class="font-semibold text-accent-fg hover:text-accent-fg">Create an account</a>
        or
        <a href="{{ route('interest.create') }}" class="font-semibold text-accent-fg hover:text-accent-fg">Register interest</a>
    </p>
</x-guest-layout>
