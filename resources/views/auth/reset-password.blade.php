<x-guest-layout title="Choose a new password" subtitle="This link can only be used once">
    <form method="POST" action="{{ route('password.store') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <div>
            <label for="email" class="block text-sm font-medium text-fg-muted mb-1">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" required value="{{ old('email', $email) }}"
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <div>
            <label for="password" class="block text-sm font-medium text-fg-muted mb-1">New password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" required
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
            <x-password-strength for="password" />
        </div>

        <div>
            <label for="password_confirmation" class="block text-sm font-medium text-fg-muted mb-1">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required
                class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
        </div>

        <x-button variant="primary" class="w-full justify-center" iconRight="lucide:arrow-right">Reset password</x-button>
    </form>
</x-guest-layout>
