<x-app-layout title="Interest registrations (Admin)">
    <x-page-header title="Interest registrations" subtitle="People who asked for early access." />
    @include('admin.partials.tabs', ['group' => 'accounts'])

    <div class="mb-4 flex items-center gap-2 text-sm">
        <a href="{{ route('admin.interest') }}"
            class="rounded-lg px-3 py-1.5 font-semibold {{ $showSpam ? 'text-fg-muted hover:bg-subtle' : 'bg-accent-soft text-accent-fg' }}">Inbox</a>
        <a href="{{ route('admin.interest', ['spam' => 1]) }}"
            class="rounded-lg px-3 py-1.5 font-semibold {{ $showSpam ? 'bg-accent-soft text-accent-fg' : 'text-fg-muted hover:bg-subtle' }}">Spam
            ({{ $spamCount }})</a>
    </div>

    <x-card padding="p-0">
        <div class="relative overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
            <table class="min-w-full divide-y divide-line">
                <thead class="bg-subtle">
                    <tr>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Name</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Email</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Company</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Type</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Message</th>
                        <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-fg-muted">Created</th>
                        <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-fg-muted">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line bg-surface">
                    @forelse($registrations as $registration)
                        <tr>
                            <td class="px-5 py-4 text-sm font-medium text-fg">{{ $registration->name }}</td>
                            <td class="px-5 py-4 text-sm text-fg-muted">
                                <a href="mailto:{{ $registration->email }}" class="text-accent-fg hover:text-accent-fg">{{ $registration->email }}</a>
                            </td>
                            <td class="px-5 py-4 text-sm text-fg-muted">{{ $registration->company ?: '—' }}</td>
                            <td class="px-5 py-4 text-sm">
                                <x-badge tone="purple">{{ str_replace('_', ' ', $registration->account_type) }}</x-badge>
                            </td>
                            <td class="max-w-sm px-5 py-4 text-sm leading-6 text-fg-muted">{{ $registration->message ?: '—' }}</td>
                            <td class="px-5 py-4 text-sm text-fg-muted">{{ $registration->created_at->format('j M Y H:i') }}</td>
                            <td class="px-5 py-4">
                                <div class="flex items-center justify-end gap-2">
                                    @if ($showSpam)
                                        <form method="POST" action="{{ route('admin.interest.not-spam', $registration) }}">
                                            @csrf
                                            @method('DELETE')
                                            <x-button size="sm" variant="secondary" icon="lucide:inbox">Not spam</x-button>
                                        </form>
                                    @elseif (in_array($registration->email, $existingUserEmails, true))
                                        <x-badge tone="success" icon="lucide:check">Created</x-badge>
                                    @else
                                        <form method="POST" action="{{ route('admin.interest.create-user', $registration) }}">
                                            @csrf
                                            <x-button size="sm" icon="lucide:user-plus">Create account</x-button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.interest.spam', $registration) }}">
                                            @csrf
                                            <x-button size="sm" variant="secondary" icon="lucide:shield-alert">Spam</x-button>
                                        </form>
                                    @endif
                                    <form method="POST" action="{{ route('admin.interest.destroy', $registration) }}"
                                        onsubmit="return confirm('Delete this request permanently? This cannot be undone.')">
                                        @csrf
                                        @method('DELETE')
                                        <x-button size="sm" variant="ghost" icon="lucide:trash-2"
                                            aria-label="Delete request from {{ $registration->email }}">Delete</x-button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-12 text-center text-sm text-fg-muted">
                                {{ $showSpam ? 'No requests marked as spam.' : 'No interest registrations yet.' }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($registrations->hasPages())
            <div class="border-t border-line px-5 py-4">
                {{ $registrations->links() }}
            </div>
        @endif
    </x-card>
</x-app-layout>
