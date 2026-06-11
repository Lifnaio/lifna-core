@php
    $tone = $export->status === 'ready' ? 'success' : ($export->status === 'processing' ? 'info' : ($export->status === 'failed' ? 'danger' : 'neutral'));
    $icon = $export->status === 'ready' ? 'lucide:check-circle-2' : ($export->status === 'processing' ? 'lucide:loader-2' : 'lucide:circle');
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
                    @elseif($export->status === 'processing')
                        <h3 class="text-base font-semibold text-slate-900">Preparing export…</h3>
                        <p class="text-xs text-slate-500">Refresh this page in a moment.</p>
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
                <x-button variant="primary" iconRight="lucide:download" class="w-full justify-center" :href="route('exports.download', $export->download_token)">Download export</x-button>
                <p class="text-xs text-slate-400 text-center mt-2">Download link expires {{ $export->expires_at?->diffForHumans() }}.</p>
            @endif
        </x-card>
    </div>
</x-app-layout>
