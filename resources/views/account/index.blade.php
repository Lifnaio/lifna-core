<x-app-layout title="Account">
    <x-page-header title="Account settings" subtitle="Profile, data rights, and account closure." icon="lucide:user-cog" />

    <div class="max-w-2xl space-y-5">
        <x-card title="Account details" subtitle="Update the details you use to sign in to Lifna.">
            <form method="POST" action="{{ route('account.profile.update') }}" class="space-y-4">
                @csrf
                @method('PATCH')

                <div>
                    <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Name</label>
                    <input id="name" name="name" type="text" value="{{ old('name', $user->name) }}" required autocomplete="name"
                        class="block w-full rounded-2xl border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                </div>

                <div>
                    <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Email address</label>
                    <input id="email" name="email" type="email" value="{{ old('email', $user->email) }}" required autocomplete="email"
                        class="block w-full rounded-2xl border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                </div>

                <div class="flex items-center justify-between gap-4 pt-1">
                    <p class="text-xs text-slate-500">Account type: <span class="font-medium text-slate-700">{{ ucfirst($user->account_type) }}</span></p>
                    <x-button icon="lucide:save">Save details</x-button>
                </div>
            </form>
        </x-card>

        <x-card title="Password" subtitle="Change your password using your current password.">
            <form method="POST" action="{{ route('account.password.update') }}" class="space-y-4">
                @csrf
                @method('PATCH')

                <div>
                    <label for="current_password" class="block text-sm font-medium text-slate-700 mb-1">Current password</label>
                    <input id="current_password" name="current_password" type="password" required autocomplete="current-password"
                        class="block w-full rounded-2xl border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="password" class="block text-sm font-medium text-slate-700 mb-1">New password</label>
                        <input id="password" name="password" type="password" required autocomplete="new-password"
                            class="block w-full rounded-2xl border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                    </div>
                    <div>
                        <label for="password_confirmation" class="block text-sm font-medium text-slate-700 mb-1">Confirm password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"
                            class="block w-full rounded-2xl border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                    </div>
                </div>

                <div class="flex justify-end">
                    <x-button icon="lucide:key-round">Update password</x-button>
                </div>
            </form>
        </x-card>

        <x-card title="Compliance details">
            <dl class="space-y-2.5 text-sm">
                @if ($user->company_name)
                    <div class="flex justify-between gap-4">
                        <dt class="text-slate-500">Company</dt>
                        <dd class="font-medium text-slate-900 text-right">{{ $user->company_name }}</dd>
                    </div>
                @endif
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">Terms accepted</dt>
                    <dd class="font-medium text-slate-900 text-right">{{ $user->terms_accepted_at?->format('d M Y H:i') ?? '—' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-slate-500">Privacy accepted</dt>
                    <dd class="font-medium text-slate-900 text-right">{{ $user->privacy_accepted_at?->format('d M Y H:i') ?? '—' }}</dd>
                </div>
            </dl>
        </x-card>

        <x-card title="Your data rights">
            <p class="text-sm text-slate-600 mb-3">
                Under GDPR and UK GDPR, you have the right to access, export, and erase your personal data. Your data is hosted in the EU.
            </p>
            <div class="space-y-1">
                <a href="{{ route('support.create', ['type' => 'general']) }}" class="flex items-center gap-2 text-sm text-purple-700 hover:text-purple-900">
                    <iconify-icon icon="lucide:download"></iconify-icon> Request a copy of your data (Subject Access Request)
                </a>
                <a href="{{ route('privacy') }}" target="_blank" class="flex items-center gap-2 text-sm text-purple-700 hover:text-purple-900">
                    <iconify-icon icon="lucide:shield"></iconify-icon> View our Privacy Policy
                </a>
            </div>
        </x-card>

        <x-card title="Delete account" tone="danger">
            <p class="text-sm text-slate-600 mb-4">
                Requesting account deletion will schedule the removal of your account and all associated sites after a
                {{ config('lifna.deletion_retention_days') }}-day retention period. This action is irreversible after the retention period.
            </p>
            <form method="POST" action="{{ route('account.delete') }}" class="space-y-3"
                onsubmit="return confirm('Are you sure? This will schedule permanent deletion of your account and all site data.')">
                @csrf
                <div>
                    <label for="confirm" class="block text-sm font-medium text-slate-700 mb-1">Type <strong>DELETE MY ACCOUNT</strong> to confirm</label>
                    <input id="confirm" name="confirm" type="text" required
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-red-500 focus:ring-red-500 text-sm">
                </div>
                <div>
                    <label for="reason" class="block text-sm font-medium text-slate-700 mb-1">Reason (optional)</label>
                    <textarea id="reason" name="reason" rows="3"
                        class="block w-full rounded-lg border-slate-300 shadow-sm focus:border-red-500 focus:ring-red-500 text-sm"></textarea>
                </div>
                <x-button variant="danger" icon="lucide:trash-2">Request account deletion</x-button>
            </form>
        </x-card>
    </div>
</x-app-layout>
