@php
    $hadEarlierSuccess = \App\Models\Deployment::query()
        ->where('environment_id', $deployment->environment_id)
        ->where('status', 'success')
        ->where('id', '<', $deployment->id)
        ->exists();
    $tone = ['success' => 'success', 'failed' => 'danger', 'running' => 'info', 'queued' => 'warning'][$deployment->status] ?? 'neutral';
    $label =
        ['success' => 'Succeeded', 'failed' => 'Failed', 'running' => 'Running', 'queued' => 'Waiting for release', 'pending' => 'Starting'][
            $deployment->status
        ] ?? ucfirst($deployment->status);
    $title = $deployment->commit_message ? str($deployment->commit_message)->before("\n")->limit(80) : 'Deployment #' . $deployment->id;
    $stepStatus = ['ok' => 'done', 'failed' => 'failed', 'skipped' => 'skipped', 'running' => 'current'];
    $steps = collect($deployment->steps ?? []);
    $stepNames = [
        'git_fetch' => 'Fetch code',
        'git_reset' => 'Check out the commit',
        'composer_platform_preflight' => 'Check PHP requirements',
        'pre_deploy_backup' => 'Back up the database',
        'release_build' => 'Build',
        'composer_install' => 'Install packages',
        'runtime_config' => 'Write settings',
        'release_activate' => 'Switch to the new release',
        'drush_updb' => 'Update the database',
        'drush_cim' => 'Import configuration',
        'config_import' => 'Import configuration',
        'drush_cr' => 'Clear caches',
        'drupal_post_install' => 'Finish the Drupal install',
        'health_check' => 'Check the site responds',
    ];
    $failedStep = $steps->firstWhere('status', 'failed');
    $envName = $deployment->environment ? app(\App\Services\SiteOverview::class)->environmentLabel($deployment->environment) : 'Environment removed';
    $who = $deployment->trigger === 'auto' ? 'Push' : ucfirst(str_replace('_', ' ', (string) $deployment->trigger));
    $canDeploy = auth()->user()?->can('deploy', $site) ?? false;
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
            <span>{{ $envName }}</span>
            @if ($deployment->commit_hash)
                <span class="font-mono text-xs">{{ substr($deployment->commit_hash, 0, 7) }}</span>
            @endif
            <span>{{ $who }}@if ($deployment->triggeredBy)
                    by {{ $deployment->triggeredBy->name }}
                    @endif · {{ ($deployment->started_at ?? $deployment->created_at)->diffForHumans() }}@if ($deployment->duration_formatted)
                        · {{ $deployment->duration_formatted }}
                    @endif
            </span>
            <span>branch <span class="font-mono text-xs">{{ $deployment->branch }}</span></span>
        </x-slot:meta>
        @if ($deployment->status === 'failed' && $deployment->environment && $canDeploy)
            <x-slot:actions>
                <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $deployment->environment->slug]) }}">
                    @csrf
                    <x-lifna::button type="submit" icon="lucide:rotate-cw">Deploy again</x-lifna::button>
                </form>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if ($deployment->status === 'failed')
        <x-alert tone="danger" :title="$failedStep
            ? ($stepNames[$failedStep['step']] ?? ucfirst(str_replace('_', ' ', $failedStep['step']))) . ' stopped'
            : 'This deployment failed'" class="mb-6" :live="false">
            @if (is_string($failedStep['message'] ?? null) && $failedStep['message'] !== '')
                {{ str($failedStep['message'])->limit(300) }}
            @endif
            {{ $hadEarlierSuccess
                ? 'Nothing was changed and the previous version is still running on ' . $envName . '.'
                : 'This was the first deployment to ' . $envName . ', so nothing is live there yet.' }}
            The log below shows where it stopped.
        </x-alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
        <div class="min-w-0 space-y-6">
            @if ($steps->isNotEmpty())
                <x-lifna::card title="Steps" :level="2">
                    <x-lifna::timeline label="Deployment steps">
                        @foreach ($steps as $step)
                            <x-lifna::timeline-item :title="$stepNames[$step['step'] ?? ''] ?? ucfirst(str_replace('_', ' ', $step['step'] ?? 'Step'))" :status="$stepStatus[$step['status'] ?? ''] ?? 'warning'"
                                :last="$loop->last">{{ ($step['status'] ?? '') === 'failed' && is_string($step['message'] ?? null) ? str($step['message'])->limit(120) : '' }}</x-lifna::timeline-item>
                        @endforeach
                    </x-lifna::timeline>
                </x-lifna::card>
            @else
                <x-lifna::card title="Steps" :level="2">
                    <p class="text-fg-muted">
                        {{ $deployment->status === 'queued' ? 'Steps appear once the deploy is released and starts.' : 'This deployment did not record its steps. The log has the detail.' }}
                    </p>
                </x-lifna::card>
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
