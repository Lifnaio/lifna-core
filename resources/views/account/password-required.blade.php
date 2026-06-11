<x-app-layout title="Change password">
    <x-page-header
        title="Change your password"
        subtitle="Your current password needs to be replaced before you can continue."
        icon="lucide:shield-alert"
    />

    <div class="max-w-2xl space-y-4">
        <x-card title="Choose a new password" subtitle="The password you just used appears in a known data breach. Use a new, unique password for Lifna." tone="warning">
            <form method="POST" action="{{ route('account.password.required.update') }}" class="space-y-4">
                @csrf
                @method('PATCH')

                <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950">
                    <div class="flex gap-3">
                        <iconify-icon icon="lucide:triangle-alert" class="mt-0.5 text-lg text-amber-700"></iconify-icon>
                        <p>
                            Your account stays paused until this password is replaced with one that has not appeared in known breach lists.
                        </p>
                    </div>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="password" class="block text-sm font-medium text-slate-700 mb-1">New password</label>
                        <input id="password" name="password" type="password" required autocomplete="new-password"
                            class="block w-full rounded-2xl border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                        <x-password-strength for="password" />
                        @error('password')
                            <p class="mt-1 text-xs font-medium text-red-700">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="password_confirmation" class="block text-sm font-medium text-slate-700 mb-1">Confirm password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"
                            class="block w-full rounded-2xl border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                    </div>
                </div>

                <p class="text-xs text-slate-500">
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
