<x-app-layout title="Agency Discount Applications">
    <x-page-header title="Agency discount applications" subtitle="Review and approve volume discount requests." />
    @include('admin.partials.tabs', ['group' => 'billing'])

    <div class="max-w-4xl space-y-4">
        @forelse($applications as $app)
            <x-card>
                <div class="flex items-start justify-between mb-4">
                    <div>
                        <h3 class="text-base font-semibold text-fg">{{ $app->agency->name }}</h3>
                        <p class="text-xs text-fg-muted mt-0.5">{{ $app->submittedBy->email ?? '—' }} · Applied {{ $app->created_at->format('d M Y') }}</p>
                        <p class="text-sm text-fg-muted mt-2">Active sites: <strong>{{ $app->active_site_count }}</strong></p>
                    </div>
                    <x-badge tone="warning">Pending</x-badge>
                </div>

                @if ($app->notes)
                    <div class="bg-subtle rounded-xl p-3 mb-4">
                        <p class="text-sm text-fg-muted">{{ $app->notes }}</p>
                    </div>
                @endif

                <form method="POST" action="{{ route('admin.discount-applications.review', $app->id) }}" class="flex flex-wrap items-center gap-2">
                    @csrf
                    <input type="text" name="admin_notes" placeholder="Admin notes (optional)"
                        class="flex-1 min-w-[200px] rounded-lg border-line-control shadow-sm focus:border-accent focus:ring-accent text-sm">
                    <button type="submit" name="decision" value="approved"
                        class="px-4 py-2 bg-success-solid hover:bg-success-solid-hover text-success-on text-sm font-semibold rounded-lg shadow-sm">
                        Approve (10% discount)
                    </button>
                    <button type="submit" name="decision" value="rejected"
                        class="px-4 py-2 bg-surface border border-danger-line text-danger-fg hover:bg-danger-soft text-sm font-semibold rounded-lg">
                        Reject
                    </button>
                </form>
            </x-card>
        @empty
            <x-card>
                <x-empty-state icon="lucide:percent" title="No pending applications"
                    description="Volume discount requests will show up here when an eligible agency applies." />
            </x-card>
        @endforelse
        <div>{{ $applications->links() }}</div>
    </div>
</x-app-layout>
