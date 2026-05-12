<x-app-layout title="Account">
    <x-page-header title="Account settings" subtitle="Profile, data rights, and account closure." icon="lucide:user-cog" />

    <div class="max-w-2xl space-y-5">
        <x-card title="Account details">
            <dl class="space-y-2.5 text-sm">
                <div class="flex justify-between">
                    <dt class="text-slate-500">Name</dt>
                    <dd class="font-medium text-slate-900">{{ $user->name }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-slate-500">Email</dt>
                    <dd class="font-medium text-slate-900">{{ $user->email }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-slate-500">Account type</dt>
                    <dd class="font-medium text-slate-900">{{ ucfirst($user->account_type) }}</dd>
                </div>
                @if ($user->company_name)
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Company</dt>
                        <dd class="font-medium text-slate-900">{{ $user->company_name }}</dd>
                    </div>
                @endif
                <div class="flex justify-between">
                    <dt class="text-slate-500">Terms accepted</dt>
                    <dd class="font-medium text-slate-900">{{ $user->terms_accepted_at?->format('d M Y H:i') ?? '—' }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-slate-500">Privacy accepted</dt>
                    <dd class="font-medium text-slate-900">{{ $user->privacy_accepted_at?->format('d M Y H:i') ?? '—' }}</dd>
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
