@php
    $tone = match ($run->status) {
        'awaiting_approval' => 'warning',
        'merged' => 'success',
        'rejected' => 'danger',
        'no_updates' => 'neutral',
        default => 'info',
    };
@endphp
<x-app-layout title="Site Update Run" :currentSite="$site">
    <x-page-header :title="'Site update run #' . $run->id" icon="lucide:refresh-cw" :subtitle="$run->created_at->format('d M Y H:i')" :breadcrumbs="[
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Site updates', 'url' => route('security-updates.index', $site->slug)],
        ['label' => '#' . $run->id],
    ]">
        <x-slot:meta>
            <x-badge :tone="$tone">{{ ucfirst(str_replace('_', ' ', $run->status)) }}</x-badge>
        </x-slot:meta>
        @if ($run->status === 'failed' && $run->packages->where('selected', true)->isNotEmpty())
            <x-slot:actions>
                <form method="POST" action="{{ route('security-updates.retry', [$site->slug, $run->id]) }}">
                    @csrf
                    <x-button icon="lucide:rotate-cw">Retry</x-button>
                </form>
            </x-slot:actions>
        @endif
    </x-page-header>

    <div class="max-w-4xl space-y-5">
        {{-- Approval action banner --}}
        @if ($run->isPendingApproval())
            <x-card tone="warning" padding="px-6 py-5">
                <div class="flex items-start gap-3">
                    <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:alert-triangle" class="text-amber-700 text-xl"></iconify-icon>
                    </div>
                    <div class="flex-1">
                        <p class="font-semibold text-slate-900">Action required</p>
                        <p class="text-sm text-slate-700 mt-1">These updates have been tested on a preview environment and are ready to deploy to live.</p>
                    </div>
                </div>
                <div class="mt-4 flex gap-2">
                    <form method="POST" action="{{ route('security-updates.approve', [$site->slug, $run->id]) }}" class="flex-1">
                        @csrf
                        <input type="hidden" name="notes" value="">
                        <x-button variant="primary" icon="lucide:check" class="w-full justify-center">Approve and deploy to live</x-button>
                    </form>
                    <form method="POST" action="{{ route('security-updates.reject', [$site->slug, $run->id]) }}" class="flex-1">
                        @csrf
                        <x-button variant="secondary" icon="lucide:x" class="w-full justify-center">Reject this update</x-button>
                    </form>
                </div>
            </x-card>
        @endif

        {{-- Packages --}}
        @if ($run->packages->isNotEmpty())
            <x-card title="Updated packages" subtitle="{{ $run->packages->count() }} package{{ $run->packages->count() === 1 ? '' : 's' }}" padding="p-0">
                <table class="min-w-full divide-y divide-slate-100">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Package</th>
                            <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Type</th>
                            <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">From</th>
                            <th class="px-5 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">To</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($run->packages as $pkg)
                            <tr class="hover:bg-slate-50">
                                <td class="px-5 py-2.5">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <code class="text-sm font-mono text-slate-900">{{ $pkg->package_name }}</code>
                                        @if ($pkg->is_security_update)
                                            <x-badge tone="danger">Security</x-badge>
                                        @endif
                                    </div>
                                    @if ($pkg->advisory_url)
                                        <a href="{{ $pkg->advisory_url }}" target="_blank" class="text-xs text-purple-700 hover:underline">View advisory →</a>
                                    @endif
                                </td>
                                <td class="px-5 py-2.5 text-sm text-slate-600">{{ ucfirst($pkg->package_type) }}</td>
                                <td class="px-5 py-2.5 text-sm text-slate-500 font-mono">{{ $pkg->current_version ?? '—' }}</td>
                                <td class="px-5 py-2.5 text-sm text-emerald-700 font-mono font-medium">{{ $pkg->new_version ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-card>
        @endif

        {{-- Review --}}
        @if ($run->approval)
            <x-card title="Review">
                <p class="text-sm text-slate-700">
                    Decision: <strong>{{ ucfirst($run->approval->decision) }}</strong>
                    @if ($run->approval->reviewer)
                        by {{ $run->approval->reviewer->name }}
                    @endif
                    @if ($run->approval->decided_at)
                        on {{ $run->approval->decided_at->format('d M Y H:i') }}
                    @endif
                </p>
                @if ($run->approval->notes)
                    <p class="text-sm text-slate-600 mt-1">Notes: {{ $run->approval->notes }}</p>
                @endif
            </x-card>
        @endif

        {{-- Log --}}
        @if ($run->log)
            <x-card title="Log">
                <x-code-log-viewer :log="$run->log" :filename="'site-update-run-' . $run->id . '.log'" maxHeight="max-h-96" showShare />
            </x-card>
        @endif
    </div>
</x-app-layout>
