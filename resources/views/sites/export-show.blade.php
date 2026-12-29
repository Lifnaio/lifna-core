@php
    $inProgress = in_array($export->status, ['pending', 'processing'], true);
    $tone = $export->status === 'ready' ? 'success' : ($inProgress ? 'info' : ($export->status === 'failed' ? 'danger' : 'neutral'));
    $failed = $export->status === 'failed';
    $icon = $export->status === 'ready' ? 'lucide:check-circle-2' : ($inProgress ? 'lucide:loader-2' : ($failed ? 'lucide:circle-x' : 'lucide:circle'));
    $failureReason = $export->failure_reason ?: 'No reason was recorded for this export. Try again, and contact support if it keeps failing.';
@endphp
<x-app-layout title="Export" :currentSite="$export->site">
    <x-lifna::page-header :title="$export->typeLabel() . ' export'" :subtitle="$export->environment?->name" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $export->site->name, 'url' => route('sites.show', $export->site->slug)],
        [
            'label' => 'Data and local development',
            'url' => route('exports.create', array_filter([$export->site->slug, 'tab' => 'export', 'env' => $export->environment?->slug])),
        ],
        ['label' => $export->typeLabel()],
    ]" />

    <div class="max-w-xl">
        <x-lifna::card>
            <div class="flex items-start gap-3 mb-4">
                <div data-export-icon-container
                    class="w-10 h-10 flex-shrink-0 rounded-full flex items-center justify-center
                    {{ $export->status === 'ready' ? 'bg-success-soft text-success-fg' : ($inProgress ? 'bg-info-soft text-info-fg' : ($failed ? 'bg-danger-soft text-danger-fg' : 'bg-subtle text-fg-muted')) }}">
                    <iconify-icon data-export-icon icon="{{ $icon }}" class="text-xl {{ $inProgress ? 'animate-spin' : '' }}"></iconify-icon>
                </div>
                <div>
                    @if ($export->status === 'ready')
                        <h2 class="text-base font-semibold text-fg">Export ready</h2>
                        <p class="text-xs text-fg-muted">Expires {{ $export->expires_at?->diffForHumans() }} ({{ $export->expires_at?->format('d M Y H:i') }})
                        </p>
                    @elseif($inProgress)
                        <h2 class="text-base font-semibold text-fg" data-export-status role="status">
                            {{ $export->status === 'pending' ? 'Export queued' : 'Preparing export…' }}</h2>
                        <p class="text-xs text-fg-muted" data-export-hint>This page updates automatically.</p>
                    @elseif ($failed)
                        <h2 class="text-base font-semibold text-fg">Export failed</h2>
                        <p class="text-sm text-fg-muted break-words" data-export-failure>{{ $failureReason }}</p>
                    @else
                        <h2 class="text-base font-semibold text-fg">Export {{ $export->status }}</h2>
                    @endif
                </div>
            </div>

            <dl class="space-y-2 text-sm mb-5 border-t border-line pt-4">
                <div class="flex justify-between">
                    <dt class="text-fg-muted">Type</dt>
                    <dd class="font-medium text-fg">{{ $export->typeLabel() }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-fg-muted">Status</dt>
                    <dd><x-lifna::badge :tone="$tone" data-export-badge>{{ ucfirst($export->status) }}</x-lifna::badge></dd>
                </div>
                @if ($export->file_size)
                    <div class="flex justify-between">
                        <dt class="text-fg-muted">Size</dt>
                        <dd class="font-medium text-fg font-mono">{{ $export->formattedFileSize() }}</dd>
                    </div>
                @endif
            </dl>

            @if ($export->isReady())
                <x-lifna::button variant="primary" iconRight="lucide:download" class="w-full justify-center" :href="$export->downloadUrl()">Download export</x-lifna::button>
                <p class="text-xs text-fg-muted text-center mt-2">This download link is valid for 10 minutes. Reopen this page for a new link until the export
                    expires.</p>
            @endif
            @if ($inProgress)
                <div data-export-result class="mt-4" aria-live="polite"></div>
                <script>
                    (() => {
                        const poll = async () => {
                            try {
                                const response = await fetch(@json(route('exports.show', $export)), {
                                    headers: {
                                        Accept: 'application/json'
                                    },
                                    cache: 'no-store'
                                });
                                if (!response.ok) {
                                    if (response.status >= 500) window.lifnaWhenAwake(poll, 10000);
                                    else document.querySelector('[data-export-status]').textContent = 'Unable to check export status';
                                    return;
                                }
                                const data = await response.json();
                                const status = document.querySelector('[data-export-status]');
                                const badge = document.querySelector('[data-export-badge]');
                                badge.textContent = data.status.charAt(0).toUpperCase() + data.status.slice(1);
                                if (data.status !== 'pending' && data.status !== 'processing') {
                                    badge.classList.remove('bg-cyan-100', 'text-cyan-800');
                                    badge.classList.add(...(data.status === 'ready' ? ['bg-success-soft', 'text-success-fg'] : ['bg-danger-soft',
                                        'text-danger-fg'
                                    ]));
                                }
                                if (data.status === 'pending' || data.status === 'processing') {
                                    status.textContent = data.status === 'pending' ? 'Export queued' : (data.stage === 'packaging' ? 'Packaging export…' :
                                        'Preparing export…');
                                    window.lifnaWhenAwake(poll, 5000);
                                    return;
                                }
                                status.textContent = data.status === 'ready' ? 'Export ready' : `Export ${data.status}`;
                                const icon = document.querySelector('[data-export-icon]');
                                icon.setAttribute('icon', data.status === 'ready' ? 'lucide:check-circle-2' : (data.status === 'failed' ? 'lucide:circle-x' :
                                    'lucide:circle'));
                                icon.classList.remove('animate-spin');
                                const iconContainer = document.querySelector('[data-export-icon-container]');
                                iconContainer.classList.remove('bg-info-soft', 'text-info-fg', 'bg-subtle', 'text-fg-muted');
                                iconContainer.classList.add(...(data.status === 'ready' ? ['bg-success-soft', 'text-success-fg'] : ['bg-danger-soft',
                                    'text-danger-fg'
                                ]));
                                const hint = document.querySelector('[data-export-hint]');
                                if (data.status === 'ready') {
                                    hint.textContent = 'Download links are valid for 10 minutes; reopen this page for a new link.';
                                } else {
                                    hint.textContent = data.failure_reason || @json($failureReason);
                                    hint.classList.replace('text-xs', 'text-sm');
                                    hint.classList.replace('text-fg-muted', 'text-fg-muted');
                                    hint.classList.add('break-words');
                                    hint.setAttribute('data-export-failure', '');
                                }
                                if (data.download_url) {
                                    const link = document.createElement('a');
                                    link.href = data.download_url;
                                    link.className =
                                        'inline-flex rounded-control bg-fg px-3 py-1.5 text-sm font-medium text-fg-inverse hover:bg-ink-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
                                    link.textContent = 'Download export';
                                    document.querySelector('[data-export-result]').append(link);
                                }
                            } catch (_) {
                                window.lifnaWhenAwake(poll, 10000);
                            }
                        };
                        window.lifnaWhenAwake(poll, 5000);
                    })();
                </script>
            @endif
        </x-lifna::card>
    </div>
</x-app-layout>
