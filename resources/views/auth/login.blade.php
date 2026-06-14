<x-guest-layout title="Sign in to Lifna" subtitle="Welcome back">
    @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
        <x-button :href="route('github.connect', ['return_to' => 'dashboard'])" variant="secondary" icon="lucide:github" class="w-full justify-center">
            Continue with GitHub
        </x-button>

        <div class="my-5 flex items-center gap-3 text-xs font-semibold uppercase text-slate-400">
            <span class="h-px flex-1 bg-slate-200"></span>
            <span>Email</span>
            <span class="h-px flex-1 bg-slate-200"></span>
        </div>
    @endif

    <form method="POST" action="{{ route('login.post') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <div>
            <div class="mb-1 flex items-center justify-between gap-3">
                <label for="password" class="block text-sm font-medium text-slate-700">Password</label>
                <a href="{{ route('password.request') }}" class="text-xs font-semibold text-purple-700 hover:text-purple-900">Reset password</a>
            </div>
            <input id="password" name="password" type="password" autocomplete="current-password" required
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="remember" class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
            <span class="text-slate-700">Remember me</span>
        </label>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Sign in</x-button>
    </form>

    <p class="mt-6 text-center text-sm text-slate-600">
        Lifna is in early access.
        <a href="{{ route('register') }}" class="font-semibold text-purple-700 hover:text-purple-900">Create an account</a>
        or
        <a href="{{ route('interest.create') }}" class="font-semibold text-purple-700 hover:text-purple-900">Register interest</a>
    </p>
</x-guest-layout>
