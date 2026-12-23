<x-app-layout title="Agency Discount Applications">
    <x-page-header title="Agency discount applications" subtitle="Review and approve volume discount requests." />
    @include('admin.partials.tabs', ['group' => 'billing'])

    <div class="max-w-4xl space-y-4">
        @forelse($applications as $app)
            <x-card>
                <div class="flex items-start justify-between mb-4">
                    <div>
                        <h3 class="text-base font-semibold text-fg">{{ $app->agency->name }}</h3>
                        <p class="text-xs text-fg-muted mt-0.5">{{ $app->submittedBy->email ?? '–' }} · Applied {{ $app->created_at->format('d M Y') }}</p>
                        <p class="text-sm text-fg-muted mt-2">Active sites: <strong>{{ $app->active_site_count }}</strong></p>
                    </div>
                    <x-badge tone="warning">Pending</x-badge>
                </div>

                @if ($app->notes)
                    <div class="bg-subtle rounded-card p-3 mb-4">
                        <p class="text-sm text-fg-muted">{{ $app->notes }}</p>
                    </div>
                @endif

                <form method="POST" action="{{ route('admin.discount-applications.review', $app->id) }}" class="flex flex-wrap items-center gap-2">
                    @csrf
                    <x-lifna::input type="text" name="admin_notes" aria-label="Admin notes (optional)" placeholder="Admin notes (optional)"
                        class="min-w-[200px]" />
                    <x-lifna::button type="submit" name="decision" value="approved">Approve 10% discount</x-lifna::button>
                    <x-lifna::button type="submit" name="decision" value="rejected" variant="secondary">Reject</x-lifna::button>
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
