@php
    $inProgress = in_array($export->status, ['pending', 'processing'], true);
    $tone = $export->status === 'ready' ? 'success' : ($inProgress ? 'info' : ($export->status === 'failed' ? 'danger' : 'neutral'));
    $icon = $export->status === 'ready' ? 'lucide:check-circle-2' : ($inProgress ? 'lucide:loader-2' : 'lucide:circle');
    $typeLabel =
        [
            'site_db' => 'Database only',
            'site_files' => 'Uploaded files',
            'site_code' => 'Code only',
            'full_site' => 'Full site',
            'local_dev_kit' => 'Lifna local dev kit',
        ][$export->type] ?? ucfirst(str_replace('_', ' ', $export->type));
@endphp
<x-app-layout title="Export ready">
    <x-page-header title="Data export" icon="lucide:download" />

    <div class="max-w-xl">
        <x-card>
            <div class="flex items-center gap-3 mb-4">
                <div
                    class="w-10 h-10 rounded-full flex items-center justify-center
                    {{ $export->status === 'ready' ? 'bg-emerald-100 text-emerald-600' : ($export->status === 'processing' ? 'bg-blue-100 text-blue-600' : 'bg-slate-100 text-slate-500') }}">
                    <iconify-icon icon="{{ $icon }}" class="text-xl {{ $export->status === 'processing' ? 'animate-spin' : '' }}"></iconify-icon>
                </div>
                <div>
                    @if ($export->status === 'ready')
                        <h3 class="text-base font-semibold text-slate-900">Export ready</h3>
                        <p class="text-xs text-slate-500">Expires {{ $export->expires_at?->diffForHumans() }} ({{ $export->expires_at?->format('d M Y H:i') }})
                        </p>
                    @elseif($inProgress)
                        <h3 class="text-base font-semibold text-slate-900" data-export-status role="status">{{ $export->status === 'pending' ? 'Export queued' : 'Preparing export…' }}</h3>
                        <p class="text-xs text-slate-500">This page updates automatically.</p>
                    @else
                        <h3 class="text-base font-semibold text-slate-900">Export {{ $export->status }}</h3>
                    @endif
                </div>
            </div>

            <dl class="space-y-2 text-sm mb-5 border-t border-slate-100 pt-4">
                <div class="flex justify-between">
                    <dt class="text-slate-500">Type</dt>
                    <dd class="font-medium text-slate-900">{{ $typeLabel }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-slate-500">Status</dt>
                    <dd><x-badge :tone="$tone">{{ ucfirst($export->status) }}</x-badge></dd>
                </div>
                @if ($export->file_size)
                    <div class="flex justify-between">
                        <dt class="text-slate-500">Size</dt>
                        <dd class="font-medium text-slate-900 font-mono">{{ number_format($export->file_size / 1024, 1) }} KB</dd>
                    </div>
                @endif
            </dl>

            @if ($export->isReady())
                <x-button variant="primary" iconRight="lucide:download" class="w-full justify-center" :href="$export->downloadUrl()">Download export</x-button>
                <p class="text-xs text-slate-400 text-center mt-2">Download link expires {{ $export->expires_at?->diffForHumans() }}.</p>
            @endif
            @if ($inProgress)
                <div data-export-result class="mt-4" aria-live="polite"></div>
                <script>
                    (() => {
                        const poll = async () => {
                            try {
                                const response = await fetch(@json(route('exports.show', $export)), { headers: { Accept: 'application/json' }, cache: 'no-store' });
                                if (!response.ok) return;
                                const data = await response.json();
                                const status = document.querySelector('[data-export-status]');
                                if (data.status === 'pending' || data.status === 'processing') {
                                    status.textContent = data.status === 'pending' ? 'Export queued' : (data.stage === 'packaging' ? 'Packaging export…' : 'Preparing export…');
                                    setTimeout(poll, 5000);
                                    return;
                                }
                                status.textContent = data.status === 'ready' ? 'Export ready' : `Export ${data.status}`;
                                if (data.download_url) {
                                    const link = document.createElement('a');
                                    link.href = data.download_url;
                                    link.className = 'inline-flex rounded-lg bg-purple-700 px-4 py-2 text-sm font-semibold text-white hover:bg-purple-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-700';
                                    link.textContent = 'Download export';
                                    document.querySelector('[data-export-result]').append(link);
                                }
                            } catch (_) {
                                setTimeout(poll, 10000);
                            }
                        };
                        setTimeout(poll, 5000);
                    })();
                </script>
            @endif
        </x-card>
    </div>
</x-app-layout>
