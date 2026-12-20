@php
    $tone = ['success' => 'success', 'failed' => 'danger', 'running' => 'info', 'queued' => 'warning'][$deployment->status] ?? 'neutral';
    $label =
        ['success' => 'Succeeded', 'failed' => 'Failed', 'running' => 'Running', 'queued' => 'Waiting for release', 'pending' => 'Starting'][
            $deployment->status
        ] ?? ucfirst($deployment->status);
    $title = $deployment->commit_message ? str($deployment->commit_message)->before("\n")->limit(80) : 'Deployment #' . $deployment->id;
    $stepStatus = ['ok' => 'done', 'failed' => 'failed', 'skipped' => 'skipped', 'running' => 'current'];
    $steps = collect($deployment->steps ?? []);
@endphp
<x-app-layout :title="'Deployment #' . $deployment->id">
    <x-page-header :title="$title" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Deployments', 'url' => route('deployments.index', $site->slug)],
        ['label' => '#' . $deployment->id],
    ]">
        <x-slot:meta>
            <x-badge :tone="$tone">{{ $label }}</x-badge>
            <span>{{ $deployment->environment->name ?? 'Environment removed' }}</span>
            <span>branch <span class="font-mono text-xs">{{ $deployment->branch }}</span></span>
            @if ($deployment->commit_hash)
                <span class="font-mono text-xs">{{ substr($deployment->commit_hash, 0, 7) }}</span>
            @endif
            <span>{{ ucfirst(str_replace('_', ' ', $deployment->trigger)) }}@if ($deployment->triggeredBy)
                    by {{ $deployment->triggeredBy->name }}
                @endif
            </span>
        </x-slot:meta>
    </x-page-header>

    @if ($deployment->status === 'failed')
        <x-alert tone="danger" title="This deployment failed" class="mb-6" :live="false">
            The previous version is still running. The steps and the log below show where it stopped.
        </x-alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-6">
            <x-card title="Timing" :level="2">
                <dl class="divide-y divide-line text-sm">
                    @foreach ([
        'Started' => $deployment->started_at?->format('d M Y H:i:s'),
        'Finished' => $deployment->finished_at?->format('d M Y H:i:s'),
        'Duration' => $deployment->duration_formatted,
    ] as $term => $value)
                        <div class="flex items-baseline justify-between gap-4 py-2">
                            <dt class="text-fg-muted">{{ $term }}</dt>
                            <dd class="text-right font-medium text-fg">{{ $value ?? 'Not yet' }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-card>

            @if ($steps->isNotEmpty())
                <x-card title="Steps" :level="2">
                    <x-lifna::timeline label="Deployment steps">
                        @foreach ($steps as $step)
                            <x-lifna::timeline-item :title="ucfirst(str_replace('_', ' ', $step['step'] ?? 'Step'))" :status="$stepStatus[$step['status'] ?? ''] ?? 'warning'" :last="$loop->last" />
                        @endforeach
                    </x-lifna::timeline>
                </x-card>
            @endif
        </div>

        <section aria-labelledby="deployment-log-heading" class="min-w-0">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <h2 id="deployment-log-heading" class="text-sm font-semibold text-fg">Deployment log</h2>
                @if ($deployment->log)
                    <div class="flex flex-wrap items-center gap-2">
                        <x-lifna::button variant="secondary" size="sm" icon="lucide:copy" type="button" data-lifna-copy="deployment-log"><span
                                data-copy-label>Copy
                                log</span></x-lifna::button>
                        <x-lifna::button variant="secondary" size="sm" icon="lucide:download" :href="route('deployments.log', [$site->slug, $deployment->id])">Download</x-lifna::button>
                        <x-lifna::dropdown id="deployment-share" label="Share" icon="lucide:share-2" align="right" size="sm">
                            <x-lifna::dropdown-item icon="lucide:link" data-copy-link="{{ route('deployments.show', [$site->slug, $deployment->id]) }}">Copy
                                link to
                                this deployment</x-lifna::dropdown-item>
                            <x-lifna::dropdown-item icon="lucide:share" data-share-link="{{ route('deployments.show', [$site->slug, $deployment->id]) }}"
                                data-share-title="{{ $site->name }} deployment #{{ $deployment->id }}" hidden>Share from this
                                device…</x-lifna::dropdown-item>
                            <x-lifna::dropdown-separator />
                            <x-lifna::dropdown-item :href="route('support.index')" icon="lucide:life-buoy">Contact Lifna support</x-lifna::dropdown-item>
                        </x-lifna::dropdown>
                    </div>
                @endif
            </div>
            @if ($deployment->log)
                <x-lifna::code-block id="deployment-log" :filename="'#' . $deployment->id . ' · ' . ($deployment->environment->name ?? 'deployment')" :copy="false" maxHeight="max-h-[32rem]"
                    class="[&_pre]:whitespace-pre-wrap [&_pre]:[overflow-wrap:anywhere]">{{ $deployment->log }}</x-lifna::code-block>
                <p class="mt-3 text-xs text-fg-muted">A link opens this page for people who can already see {{ $site->name }}. It does not make the log
                    public.</p>
            @else
                <x-card>
                    <x-empty-state icon="lucide:scroll-text" title="No log yet" :level="3"
                        description="The log appears here once the deployment starts running." />
                </x-card>
            @endif
        </section>
    </div>

    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        (function() {
            const share = document.querySelector('[data-share-link]');
            // Sharing from the device is only offered where the browser supports it.
            if (share && navigator.share) share.hidden = false;
            document.addEventListener('click', event => {
                const copy = event.target.closest('[data-copy-link]');
                if (copy) navigator.clipboard?.writeText(copy.dataset.copyLink);
                const item = event.target.closest('[data-share-link]');
                if (item) navigator.share?.({
                    title: item.dataset.shareTitle,
                    url: item.dataset.shareLink
                }).catch(() => {});
            });
        })();
    </script>
</x-app-layout>
