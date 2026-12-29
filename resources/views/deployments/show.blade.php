@php
    $hadEarlierSuccess = \App\Models\Deployment::query()
        ->where('environment_id', $deployment->environment_id)
        ->where('status', 'success')
        ->where('id', '<', $deployment->id)
        ->exists();
    $tone = ['success' => 'success', 'failed' => 'danger', 'running' => 'info', 'pending' => 'info', 'queued' => 'warning'][$deployment->status] ?? 'neutral';
    $label =
        [
            'success' => 'Succeeded',
            'failed' => 'Failed',
            'running' => 'Deploying',
            'queued' => 'Waiting for release',
            'pending' => 'Deploying',
            'cancelled' => $deployment->replacedById() === null ? 'Cancelled' : 'Replaced',
        ][$deployment->status] ?? ucfirst($deployment->status);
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
    // A deploy that is running, or stopped early, records no steps of its own; the action that ran it knows how far it got.
    $actionSteps = $steps->isEmpty() && $action ? collect($action->steps ?? []) : collect();
    $failedStep = $steps->firstWhere('status', 'failed');
    $envName = $deployment->environment ? app(\App\Services\SiteOverview::class)->environmentLabel($deployment->environment) : 'Environment removed';
    $who = $deployment->trigger === 'auto' ? 'Push' : ucfirst(str_replace('_', ' ', (string) $deployment->trigger));
    $canDeploy = auth()->user()?->can('deploy', $site) ?? false;
@endphp
<x-app-layout :title="'Deployment #' . $deployment->id">
    <x-page-header :title="$title" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Deployments', 'url' => route('deployments.index', array_filter([$site->slug, 'env' => $deployment->environment?->slug]))],
        ['label' => '#' . $deployment->id],
    ]">
        <x-slot:meta>
            <x-badge :tone="$tone">{{ $label }}</x-badge>
            <span>to {{ $envName }}</span>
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

    @php
        $commitUrl = $site->gitCommitUrl($deployment->commit_hash);
        $moment = fn($at) => $at ? \Illuminate\Support\Carbon::parse($at) : null;
        $started = $moment($deployment->started_at);
        $finished = $moment($deployment->finished_at);
    @endphp
    <dl class="mb-6 grid grid-cols-2 gap-px overflow-hidden rounded-card border border-line bg-line text-sm sm:grid-cols-3 lg:grid-cols-6" data-deployment-facts>
        <div class="min-w-0 bg-surface px-4 py-3">
            <dt class="text-xs text-fg-muted">Environment</dt>
            <dd class="mt-0.5 break-words text-fg">
                @if ($deployment->environment && !$deployment->environment->trashed())
                    <x-lifna::link :href="route('environments.show', [$site->slug, $deployment->environment->slug])" :subtle="true">{{ $envName }}</x-lifna::link>
                @else
                    {{ $envName }}
                @endif
            </dd>
        </div>
        <div class="min-w-0 bg-surface px-4 py-3">
            <dt class="text-xs text-fg-muted">Commit</dt>
            <dd class="mt-0.5 min-w-0 text-fg">
                @if ($commitUrl)
                    <x-lifna::link :href="$commitUrl" :external="true" :subtle="true"
                        class="font-mono text-xs">{{ substr($deployment->commit_hash, 0, 7) }}</x-lifna::link>
                @else
                    <span class="font-mono text-xs">{{ substr((string) $deployment->commit_hash, 0, 7) ?: 'Not recorded' }}</span>
                @endif
                <span class="block truncate font-mono text-xs text-fg-muted" title="{{ $deployment->branch }}">{{ $deployment->branch }}</span>
            </dd>
        </div>
        <div class="min-w-0 bg-surface px-4 py-3">
            <dt class="text-xs text-fg-muted">Trigger</dt>
            <dd class="mt-0.5 break-words text-fg">{{ $who }}{{ $deployment->triggeredBy ? ' by ' . $deployment->triggeredBy->name : '' }}</dd>
        </div>
        @foreach (['Started' => $started, 'Completed' => $finished] as $factLabel => $at)
            <div class="min-w-0 bg-surface px-4 py-3">
                <dt class="text-xs text-fg-muted">{{ $factLabel }}</dt>
                <dd class="mt-0.5 text-fg">
                    @if ($at)
                        <time datetime="{{ $at->toIso8601String() }}">{{ $at->format('j M, H:i') }} UTC<span
                                class="block text-xs text-fg-muted">{{ $at->diffForHumans() }}</span></time>
                    @else
                        {{ $deployment->isInProgress() && $factLabel === 'Completed' ? 'Still running' : ($deployment->status === 'queued' ? 'Not yet' : 'Not recorded') }}
                    @endif
                </dd>
            </div>
        @endforeach
        <div class="min-w-0 bg-surface px-4 py-3">
            <dt class="text-xs text-fg-muted">Duration</dt>
            <dd class="mt-0.5 font-mono text-xs leading-5 text-fg">
                {{ $deployment->duration_formatted ?: ($deployment->isInProgress() ? 'Still running' : 'Not recorded') }}</dd>
        </div>
    </dl>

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

    @if ($deployment->replacedById() !== null)
        <x-lifna::alert tone="info" :live="false" class="mb-6" :title="$replacement ? 'Replaced by ' . $replacement->shortCommit() : 'Replaced by a newer deploy'" data-deploy-replaced>
            This push was waiting for release and never ran. A newer deploy of {{ $deployment->branch }} went out instead, so nothing failed.
            @if ($replacement)
                <x-lifna::link :href="route('deployments.show', [$site->slug, $replacement->id])">Open the deploy that ran</x-lifna::link>
            @endif
        </x-lifna::alert>
    @endif

    @if ($deployment->isInProgress() && $action)
        <div class="mb-6">
            <x-live-action-strip :action="$action" :site="$site" :log="false" :steps="false" />
        </div>
    @endif

    {{-- Steps only take a column when the deploy recorded some; otherwise the log gets the full width. --}}
    <div @class([
        'grid gap-6',
        'lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]' =>
            $steps->isNotEmpty() || $actionSteps->isNotEmpty(),
    ])>
        @if ($steps->isNotEmpty() || $actionSteps->isNotEmpty())
            <div class="min-w-0 space-y-6">
                <x-lifna::card title="Steps" :level="2">
                    @if ($actionSteps->isNotEmpty())
                        @include('components.partials.action-steps')
                    @else
                        <x-lifna::timeline label="Deployment steps">
                            @foreach ($steps as $step)
                                <x-lifna::timeline-item :title="$stepNames[$step['step'] ?? ''] ?? ucfirst(str_replace('_', ' ', $step['step'] ?? 'Step'))" :status="$stepStatus[$step['status'] ?? ''] ?? 'warning'"
                                    :last="$loop->last">{{ ($step['status'] ?? '') === 'failed' && is_string($step['message'] ?? null) ? str($step['message'])->limit(120) : '' }}</x-lifna::timeline-item>
                            @endforeach
                        </x-lifna::timeline>
                    @endif
                </x-lifna::card>
            </div>
        @endif

        <section aria-labelledby="deployment-log-heading" class="min-w-0">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <h2 id="deployment-log-heading" class="text-sm font-semibold text-fg">Deployment log</h2>
                @if ($deployment->log)
                    <x-lifna::dropdown id="deployment-share" label="Share" icon="lucide:share-2" align="right" size="sm">
                        <x-lifna::dropdown-item icon="lucide:link" data-copy-link="{{ route('deployments.show', [$site->slug, $deployment->id]) }}">Copy link
                            to this deployment</x-lifna::dropdown-item>
                        <x-lifna::dropdown-item icon="lucide:share" data-share-link="{{ route('deployments.show', [$site->slug, $deployment->id]) }}"
                            data-share-title="{{ $site->name }} deployment #{{ $deployment->id }}" hidden>Share from this device…</x-lifna::dropdown-item>
                        <x-lifna::dropdown-separator />
                        <x-lifna::dropdown-item :href="route('support.index')" icon="lucide:life-buoy">Contact Lifna support</x-lifna::dropdown-item>
                    </x-lifna::dropdown>
                @endif
            </div>
            <x-lifna::log-viewer id="deployment-log" :log="(string) $deployment->log" :source="'#' . $deployment->id . ' · ' . ($deployment->environment->name ?? 'deployment')" :filename="'deployment-' . $deployment->id . '.log'" :download-url="$deployment->log ? route('deployments.log', [$site->slug, $deployment->id]) : null" :state="$deployment->log ? null : (in_array($deployment->status, ['running', 'deploying', 'pending'], true) ? 'streaming' : 'empty')"
                :empty-message="$deployment->status === 'queued' ? 'The log starts once this deploy is released.' : 'This deployment did not record a log.'" :highlight="$deployment->status === 'failed' ? 'first-error' : 'none'" />
            @if ($deployment->log)
                <p class="mt-3 text-xs text-fg-muted">A link opens this page for people who can already see {{ $site->name }}. It does not make the log
                    public.</p>
            @endif
        </section>
    </div>

    <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
        (function() {
            const share = document.querySelector('[data-share-link]');
            // On a phone the log is taller than its box, so open it at the line that stopped the deploy.
            const stopped = document.querySelector('#deployment-log [data-log-first-error]');
            const log = stopped?.closest('[data-log-body]');
            if (log) log.scrollTop += stopped.getBoundingClientRect().bottom - log.getBoundingClientRect().bottom + 40;
            // Sharing from the device is only offered where the browser supports it.
            if (share && navigator.share) share.hidden = false;
            @if ($deployment->isInProgress())
                const logUrl = @json(route('deployments.log', [$site->slug, $deployment->id]));
                let shownLog = '';
                document.addEventListener('lifna:action-progress', async () => {
                    // The log does not exist until the first line is written.
                    const response = await fetch(logUrl, {
                        cache: 'no-store'
                    }).catch(() => null);
                    const text = response?.ok ? await response.text() : '';
                    if (!text || text === shownLog) return;
                    shownLog = text;
                    window.lifnaLog?.set('deployment-log', text, 'streaming');
                });
                document.addEventListener('lifna:action-complete', () => window.location.reload());
            @endif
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
