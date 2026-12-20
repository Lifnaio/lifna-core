<x-guest-layout title="Reset your password" subtitle="Request a one-time reset link">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-fg-muted mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <x-button variant="primary" class="w-full justify-center" icon="lucide:mail">Send reset link</x-button>
    </form>

    <p class="mt-6 text-center text-sm text-fg-muted">
        <a href="{{ route('login') }}" class="font-semibold text-accent-fg hover:text-accent-fg">Back to sign in</a>
    </p>
</x-guest-layout>
