<x-app-layout title="Interest registrations (Admin)">
    <x-page-header title="Interest registrations" subtitle="People who asked for early access." icon="lucide:mail-plus" />

    <x-card padding="p-0">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Name</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Email</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Company</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Type</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Message</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Created</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Account</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    @forelse($registrations as $registration)
                        <tr>
                            <td class="px-5 py-4 text-sm font-medium text-slate-900">{{ $registration->name }}</td>
                            <td class="px-5 py-4 text-sm text-slate-600">
                                <a href="mailto:{{ $registration->email }}" class="text-purple-700 hover:text-purple-900">{{ $registration->email }}</a>
                            </td>
                            <td class="px-5 py-4 text-sm text-slate-600">{{ $registration->company ?: '—' }}</td>
                            <td class="px-5 py-4 text-sm">
                                <x-badge tone="purple">{{ str_replace('_', ' ', $registration->account_type) }}</x-badge>
                            </td>
                            <td class="max-w-sm px-5 py-4 text-sm leading-6 text-slate-600">{{ $registration->message ?: '—' }}</td>
                            <td class="px-5 py-4 text-sm text-slate-500">{{ $registration->created_at->format('j M Y H:i') }}</td>
                            <td class="px-5 py-4 text-right">
                                @if (in_array($registration->email, $existingUserEmails, true))
                                    <x-badge tone="success" icon="lucide:check">Created</x-badge>
                                @else
                                    <form method="POST" action="{{ route('admin.interest.create-user', $registration) }}">
                                        @csrf
                                        <x-button size="sm" icon="lucide:user-plus">Create account</x-button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-12 text-center text-sm text-slate-500">No interest registrations yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($registrations->hasPages())
            <div class="border-t border-slate-100 px-5 py-4">
                {{ $registrations->links() }}
            </div>
        @endif
    </x-card>
</x-app-layout>
