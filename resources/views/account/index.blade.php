<x-app-layout title="Account">
    <div class="max-w-2xl mx-auto space-y-6">
        <h1 class="text-2xl font-bold text-gray-900">Account settings</h1>

        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <h2 class="text-base font-semibold text-gray-900 mb-4">Account details</h2>
            <dl class="space-y-3 text-sm">
                <div class="flex justify-between"><dt class="text-gray-500">Name</dt><dd class="font-medium">{{ $user->name }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500">Email</dt><dd class="font-medium">{{ $user->email }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500">Account type</dt><dd class="font-medium">{{ ucfirst($user->account_type) }}</dd></div>
                @if($user->company_name)
                <div class="flex justify-between"><dt class="text-gray-500">Company</dt><dd class="font-medium">{{ $user->company_name }}</dd></div>
                @endif
                <div class="flex justify-between"><dt class="text-gray-500">Terms accepted</dt><dd class="font-medium">{{ $user->terms_accepted_at?->format('d M Y H:i') ?? '—' }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500">Privacy accepted</dt><dd class="font-medium">{{ $user->privacy_accepted_at?->format('d M Y H:i') ?? '—' }}</dd></div>
            </dl>
        </div>

        {{-- Data rights --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6">
            <h2 class="text-base font-semibold text-gray-900 mb-2">Your data rights</h2>
            <p class="text-sm text-gray-600 mb-4">Under GDPR and UK GDPR, you have the right to access, export, and erase your personal data. Your data is hosted in the EU.</p>
            <div class="space-y-2">
                <a href="{{ route('support.create', ['type' => 'general']) }}" class="block text-sm text-purple-600 hover:underline">
                    Request a copy of your data (Subject Access Request)
                </a>
                <a href="{{ route('privacy') }}" class="block text-sm text-purple-600 hover:underline" target="_blank">
                    View our Privacy Policy
                </a>
            </div>
        </div>

        {{-- Danger zone --}}
        <div class="bg-white rounded-xl border border-red-200 p-6">
            <h2 class="text-base font-semibold text-red-900 mb-2">Delete account</h2>
            <p class="text-sm text-gray-600 mb-4">
                Requesting account deletion will schedule the removal of your account and all associated sites after a {{ config('lifna.deletion_retention_days') }}-day retention period.
                This action is irreversible after the retention period.
            </p>
            <form method="POST" action="{{ route('account.delete') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="confirm" class="block text-sm font-medium text-gray-700 mb-1">
                        Type <strong>DELETE MY ACCOUNT</strong> to confirm
                    </label>
                    <input id="confirm" name="confirm" type="text" required
                           class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-red-500 focus:ring-red-500 text-sm">
                </div>
                <div>
                    <label for="reason" class="block text-sm font-medium text-gray-700 mb-1">Reason (optional)</label>
                    <textarea id="reason" name="reason" rows="3"
                              class="block w-full rounded-lg border-gray-300 shadow-sm focus:border-red-500 focus:ring-red-500 text-sm"></textarea>
                </div>
                <button type="submit"
                        onclick="return confirm('Are you sure? This will schedule permanent deletion of your account and all site data.')"
                        class="px-6 py-2.5 bg-red-600 text-white text-sm font-semibold rounded-lg hover:bg-red-700 transition-colors">
                    Request account deletion
                </button>
            </form>
        </div>
    </div>
</x-app-layout>
