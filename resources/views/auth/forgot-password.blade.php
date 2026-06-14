<x-guest-layout title="Reset your password" subtitle="Request a one-time reset link">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <div>
            <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email') }}"
                class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
        </div>

        <x-button variant="primary" class="w-full justify-center" icon="lucide:mail">Send reset link</x-button>
    </form>

    <p class="mt-6 text-center text-sm text-slate-600">
        <a href="{{ route('login') }}" class="font-semibold text-purple-700 hover:text-purple-900">Back to sign in</a>
    </p>
</x-guest-layout>
