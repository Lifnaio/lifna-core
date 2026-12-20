<x-app-layout title="Change password">
    <x-page-header title="Change your password" subtitle="Your current password needs to be replaced before you can continue." icon="lucide:shield-alert" />

    <div class="max-w-2xl space-y-4">
        <x-card title="Choose a new password" subtitle="The password you just used appears in a known data breach. Use a new, unique password for Lifna."
            tone="warning">
            <form method="POST" action="{{ route('account.password.required.update') }}" class="space-y-4">
                @csrf
                @method('PATCH')

                <div class="rounded-xl border border-warning-line bg-warning-soft px-4 py-3 text-sm text-warning-fg">
                    <div class="flex gap-3">
                        <iconify-icon icon="lucide:triangle-alert" class="mt-0.5 text-lg text-warning-fg"></iconify-icon>
                        <p>
                            Your account stays paused until this password is replaced with one that has not appeared in known breach lists.
                        </p>
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="password" class="block text-sm font-medium text-fg-muted mb-1">New password</label>
                        <input id="password" name="password" type="password" required autocomplete="new-password"
                            class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                        <x-password-strength for="password" />
                        @error('password')
                            <p class="mt-1 text-xs font-medium text-danger-fg">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="password_confirmation" class="block text-sm font-medium text-fg-muted mb-1">Confirm password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"
                            class="block w-full rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                    </div>
                </div>

                <p class="text-xs text-fg-muted">
                    Use at least 10 characters. Reused passwords from breach lists are rejected.
                </p>

                <div class="flex justify-end">
                    <x-button icon="lucide:key-round">Update password</x-button>
                </div>
            </form>
        </x-card>

        <form method="POST" action="{{ route('logout') }}" class="flex justify-end">
            @csrf
            <x-button variant="secondary" icon="lucide:log-out">Sign out</x-button>
        </form>
    </div>
</x-app-layout>
