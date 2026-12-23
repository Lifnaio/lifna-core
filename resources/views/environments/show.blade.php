@inject('shellTokens', 'App\Services\ShellTokenService')
@php
    $activeAction = $env
        ->actions()
        ->whereIn('status', ['pending', 'running'])
        ->latest('id')
        ->first();
    $activeActionId = $activeAction?->id;
    $hasActiveAction = (bool) $activeAction;
    $isWorking = in_array($env->status, ['syncing', 'deploying', 'provisioning'], true) || $hasActiveAction;

    $envDiff = $env->envVarPendingDiff();
    $hasPendingEnv = $env->getPendingEnvVarsDecrypted() !== null;
    $pendingEnvChangeCount = count($envDiff['added']) + count($envDiff['changed']) + count($envDiff['removed']);
    $queued = $env->pendingDeployments()->with('triggeredBy')->get();
    // Over-fetch so collapsed cron runs don't leave the card short of entries.
    $activity = app(\App\Services\ActivityTimeline::class)->collapse(
        $env
            ->actions()
            ->with(['user', 'environment', 'site'])
            ->when($activeActionId, fn($query) => $query->whereKeyNot($activeActionId))
            ->take(30)
            ->get(),
        6,
    );

    $statusTone = match (true) {
        $env->status === 'active' => 'success',
        in_array($env->status, ['deploying', 'syncing', 'provisioning']) => 'info',
        $env->status === 'failed' => 'danger',
        default => 'neutral',
    };

    $lastError = $env->actions()->where('status', 'failed')->latest('id')->first();
    $currentErrorMessage = $env->status === 'failed' ? ($env->health_message ?: ($lastError?->message ?: $lastError?->activity_title)) : null;
    $healthMessage = $env->status !== 'failed' ? $env->health_message : null;
    $lastBackup = $env->backups()->where('status', 'complete')->latest('id')->first();
    $failedDeploysIn24h = $env->actions()->where('type', 'deploy')->where('status', 'failed')->where('created_at', '>=', now()->subDay())->count();
    $isManualDeploy = $env->isManualDeploy();
    $deployModeTone = $isManualDeploy ? 'warning' : 'success';
    $deployModeLabel = $isManualDeploy ? 'Manual' : 'Automatic';
    $autoSecurityUpdatesEnabled = $site->pilot_security_updates_enabled ?? true;
    $hasRecentBackup = $lastBackup && $lastBackup->created_at->gt(now()->subDay());
    $backupTone = $hasRecentBackup ? 'success' : 'warning';
    $backupMessage = $hasRecentBackup
        ? 'Recent backup completed'
        : 'No recent backup ' . ($lastBackup ? '(last ' . $lastBackup->created_at->diffForHumans() . ')' : '(never)');
    $failedDeployTone = $failedDeploysIn24h === 0 ? 'success' : 'danger';
    $failedDeployMessage =
        $failedDeploysIn24h === 0 ? 'No failed deploys in 24h' : $failedDeploysIn24h . ' failed deploy' . ($failedDeploysIn24h === 1 ? '' : 's') . ' in 24h';
    $securityUpdatesTone = $autoSecurityUpdatesEnabled ? 'success' : 'warning';
    $securityUpdatesMessage = $autoSecurityUpdatesEnabled ? 'Auto security updates enabled' : 'Auto security updates disabled';
    $showHealthMessage = filled($healthMessage);
    $showCurrentError = filled($currentErrorMessage);
    $showLastErrorLink = (bool) $lastError;
    $lastErrorUrl = $lastError ? route('actions.show', [$site->slug, $lastError->id]) : '#';
    $latestDeployment = $showCurrentError ? \App\Models\Deployment::where('environment_id', $env->id)->latest('id')->first() : null;
    $pilotFixLink =
        $latestDeployment && auth()->user()?->can('update', $site) ? app(\App\Services\PilotApi\PilotLinks::class)->fixDeployment($latestDeployment) : null;
    $syncWarning = session('sync_warning');
    $syncSource = session('sync_source');
    $syncMode = session('sync_mode', 'full');
    $syncSourceOptions = $site->environments
        ->where('slug', '!=', $env->slug)
        ->map(fn($otherEnv) => '<option value="' . e($otherEnv->slug) . '">' . e($otherEnv->name) . '</option>')
        ->implode('');
    $envCount = count($env->getEnvVarsDecrypted());
    $lastCheckedAt = $env->last_health_check_at ?? $env->updated_at;

    $primaryActionLabel = match (true) {
        $env->status === 'deploying' => 'Deploying…',
        $env->status === 'syncing' => 'Syncing…',
        $env->status === 'provisioning' => 'Provisioning…',
        $hasActiveAction && $activeAction->type === 'cron' => 'Running cron…',
        $hasActiveAction && $activeAction->type === 'cache_clear' => 'Clearing cache…',
        $hasActiveAction && $activeAction->type === 'backup' => 'Backing up…',
        $hasActiveAction && $activeAction->type === 'restore' => 'Restoring…',
        $hasActiveAction => 'Working…',
        default => 'Deploy',
    };

    $primaryStateLabel = match ($activeAction?->type) {
        'deploy' => 'Deploying',
        'sync' => 'Syncing',
        'backup' => 'Backing up',
        'restore' => 'Restoring',
        'cron' => 'Running cron',
        'cache_clear' => 'Clearing cache',
        'sanitize' => 'Sanitising database',
        'provision' => 'Provisioning',
        'restart' => 'Restarting',
        default => 'Working',
    };

@endphp

<x-app-layout :title="$env->label() . ' · ' . $site->name" :currentSite="$site">
    @if ($isWorking && !$hasActiveAction)
        <script>
            window.lifnaAutoRefreshSeconds = 8;
        </script>
    @endif

    @if ($canEdit)
        <form id="clear-cache-{{ $env->slug }}" method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}" class="hidden">
            @csrf
        </form>
        <form id="run-cron-{{ $env->slug }}" method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}" class="hidden">
            @csrf
        </form>
        <form id="admin-login-{{ $env->slug }}" method="POST" action="{{ route('environments.admin-login', [$site->slug, $env->slug]) }}" class="hidden"
            data-admin-login-form>
            @csrf
        </form>
    @endif

    @php
        $envKind = match ($env->type) {
            'production' => 'The live site. Changes here reach your visitors.',
            'preview' => 'A temporary copy for one branch. Safe to change.',
            default => 'A copy of the site that follows the ' . $env->branch . ' branch. Safe to change.',
        };
        $settingsLink = fn(string $tab) => route('sites.settings', [$site->slug, 'tab' => $tab, 'env' => $env->slug]);
        $lookCloser = array_filter([
            ['url' => route('sites.radar', [$site->slug, 'env' => $env->slug]), 'icon' => 'lucide:scroll-text', 'label' => 'Logs and errors'],
            $performance !== null
                ? [
                    'url' => route('sites.radar', [$site->slug, 'env' => $env->slug, 'view' => 'performance']),
                    'icon' => 'lucide:gauge',
                    'label' => 'Performance',
                ]
                : null,
            ['url' => route('sites.backups', [$site->slug, 'env' => $env->slug]), 'icon' => 'lucide:archive', 'label' => 'Backups'],
            $canEdit ? ['url' => $settingsLink('variables'), 'icon' => 'lucide:key-round', 'label' => 'Variables and secrets'] : null,
            $canEdit ? ['url' => $settingsLink('workers'), 'icon' => 'lucide:cog', 'label' => 'Workers and jobs'] : null,
            $canEdit ? ['url' => $settingsLink('build'), 'icon' => 'lucide:hammer', 'label' => 'Build and deploy'] : null,
            $site->git_repository_url
                ? ['url' => $site->git_repository_url, 'icon' => 'lucide:github', 'brand' => 'github', 'label' => 'Repository on GitHub', 'external' => true]
                : null,
        ]);
        $pickerLabels = ['production' => 'Production', 'development' => 'Test', 'preview' => 'Preview'];
        // Named by what it is (as the mockups do): "Test", "Preview: pr-42", with its own name added when it says more.
        $envTitle =
            ($pickerLabels[$env->type] ?? ucfirst((string) $env->type)) .
            ($env->isProduction() || in_array(strtolower((string) $env->name), ['develop', 'development', 'test', 'main'], true) ? '' : ': ' . $env->name);
        $currentPhp = $env->phpVersion();
        $phpEndsSoon = in_array($currentPhp, config('lifna.legacy_php_versions', []), true);
        $hasCustomDomain = filled($env->custom_domain);
        $customDomainTarget = parse_url((string) $env->url, PHP_URL_HOST);
        // Status and last deploy read the deployment records, so an environment that has never deployed
        // successfully is not called live, and a failed deploy shows as the last one.
        $notLiveState = app(\App\Services\SiteOverview::class)->notLiveEnvironments($site)[$env->id] ?? null;
        $latestDeployment = $env->deployments()->latest('id')->first();
        $statusStat = match (true) {
            $env->status === 'active' && $notLiveState !== null => [
                'label' => 'Status',
                'value' => $notLiveState[1],
                'hint' => $notLiveState[1] === 'Setup not finished' ? 'Visitors see the Drupal installer' : 'Nothing of the site is served yet',
            ],
            $env->status === 'active' => ['label' => 'Status', 'value' => 'Live', 'hint' => $healthMessage ?: 'Health checks passing'],
            default => ['label' => 'Status', 'value' => ucfirst($env->status), 'hint' => $healthMessage],
        };
        $lastDeployStat = $latestDeployment
            ? [
                'label' => 'Last deploy',
                'value' => match ($latestDeployment->status) {
                    'success', 'deployed' => 'Succeeded',
                    'failed' => 'Failed',
                    'queued' => 'Waiting for release',
                    'superseded' => 'Replaced',
                    default => 'In progress',
                },
                'hint' => ($latestDeployment->finished_at ?? $latestDeployment->created_at)?->diffForHumans(),
            ]
            : ['label' => 'Last deploy', 'value' => 'None yet', 'hint' => null];
        $envStats = [
            $statusStat,
            ['label' => 'Branch', 'value' => $env->branch, 'hint' => $env->source ? 'Copied from ' . $env->source->label() : null],
            [
                'label' => 'Releases',
                'value' => $isManualDeploy ? 'By hand' : 'On push',
                'hint' => $isManualDeploy ? 'Pushes wait for you' : 'Every push to ' . $env->branch,
            ],
            $lastDeployStat,
        ];
        $autoButtonDisabled = !$canEdit || !$isManualDeploy;
        $manualButtonDisabled = !$canEdit || $isManualDeploy;
        $settingRow = 'flex flex-col gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between sm:gap-8';
    @endphp

    <x-page-header :title="$envTitle" :subtitle="$envKind" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Environments', 'url' => route('sites.environments', $site->slug)],
        ['label' => $envTitle],
    ]">
        <x-slot:actions>
            @if ($env->server_path)
                <x-lifna::button variant="secondary" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $env->slug])" target="_blank" rel="noopener">Visit</x-lifna::button>
            @endif
            @if ($env->isPreview() && $env->status === 'paused')
                @can('update', $site)
                    <form method="POST" action="{{ route('environments.start', [$site->slug, $env->slug]) }}">
                        @csrf
                        <x-lifna::button type="submit" icon="lucide:play">Start preview</x-lifna::button>
                    </form>
                @endcan
            @else
                @can('deploy', $site)
                    <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $env->slug]) }}" data-deploy-form data-primary-deploy-form>
                        @csrf
                        <x-lifna::button type="submit" :icon="$hasActiveAction ? 'lucide:loader-2' : 'lucide:rocket'"
                            :disabled="$hasActiveAction">{{ $primaryActionLabel === 'Deploy' ? 'Deploy ' . $env->branch : $primaryActionLabel }}</x-lifna::button>
                    </form>
                @endcan
            @endif
            @if ($canEdit)
                <x-lifna::dropdown id="env-more" icon="lucide:ellipsis" :ariaLabel="'More actions for ' . $env->label()" align="right" variant="secondary">
                    @if ($env->server_path)
                        <x-lifna::dropdown-item icon="lucide:log-in" data-submit-form="admin-login-{{ $env->slug }}">Admin login</x-lifna::dropdown-item>
                    @endif
                    @if ($shellTokens->isConfigured())
                        <x-lifna::dropdown-item icon="lucide:terminal" data-shell-open
                            data-start-url="{{ route('environments.shell-start', [$site->slug, $env->slug]) }}" data-env-name="{{ $env->label() }}"
                            data-is-prod="{{ $env->isProduction() ? '1' : '0' }}">Open console</x-lifna::dropdown-item>
                    @endif
                    <x-lifna::dropdown-item icon="lucide:copy" href="#copy-data">Copy data from…</x-lifna::dropdown-item>
                    <x-lifna::dropdown-item icon="lucide:clock" data-submit-form="run-cron-{{ $env->slug }}">Run cron now</x-lifna::dropdown-item>
                    <x-lifna::dropdown-item icon="lucide:eraser" data-submit-form="clear-cache-{{ $env->slug }}">Clear caches</x-lifna::dropdown-item>
                </x-lifna::dropdown>
            @endif
        </x-slot:actions>
    </x-page-header>

    <form method="GET" action="{{ route('sites.environments', $site->slug) }}"
        class="mb-5 flex flex-wrap items-end gap-x-4 gap-y-2 rounded-card border border-line bg-surface p-3" data-environment-picker>
        <div class="w-full sm:w-64">
            <x-lifna::label for="environment-switch">Environment</x-lifna::label>
            <x-lifna::select id="environment-switch" name="env" data-auto-submit>
                @foreach ($environments as $other)
                    <option value="{{ $other->slug }}" @selected($other->id === $env->id)>
                        {{ ($pickerLabels[$other->type] ?? ucfirst($other->type)) . ($other->isProduction() ? '' : ': ' . $other->name) }}</option>
                @endforeach
            </x-lifna::select>
        </div>
        <x-lifna::button variant="secondary" type="submit" data-auto-submit-fallback>Show</x-lifna::button>
        <p class="flex min-h-9 flex-1 flex-wrap items-center gap-2 text-fg-muted">
            @if ($env->isProduction())
                <x-lifna::badge icon="lucide:globe">Live site</x-lifna::badge>
            @elseif ($env->type === 'preview')
                <x-lifna::badge tone="info" icon="lucide:git-pull-request">Preview</x-lifna::badge>
            @else
                <x-lifna::badge icon="lucide:flask-conical">Test</x-lifna::badge>
            @endif
            <span class="break-all font-mono text-xs">{{ parse_url((string) $env->url, PHP_URL_HOST) ?: $env->url }}</span>
            @if ($env->autoStopsAt())
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:timer"></iconify-icon> stops at
                    {{ $env->autoStopsAt()->format('H:i M j') }}</span>
            @endif
        </p>
    </form>
    @include('components.partials.auto-submit')

    <x-lifna::stats class="mb-6" :items="$envStats" />

    @if ($showCurrentError)
        <x-lifna::alert tone="danger" title="Something needs fixing" :live="false" class="mb-6">
            {{ $currentErrorMessage }}
            @if ($showLastErrorLink || $pilotFixLink)
                <x-slot:actions>
                    @if ($showLastErrorLink)
                        <x-lifna::button size="sm" variant="secondary" :href="$lastErrorUrl">View the log</x-lifna::button>
                    @endif
                    @if ($pilotFixLink)
                        <x-lifna::button size="sm" variant="secondary" icon="lucide:sparkles" :href="$pilotFixLink" target="_blank"
                            rel="noopener">{{ __('Fix with Pilot') }}</x-lifna::button>
                    @endif
                </x-slot:actions>
            @endif
        </x-lifna::alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <div class="min-w-0 space-y-8">
            <div data-live-action-slot @if (!$hasActiveAction) hidden @endif>
                @if ($hasActiveAction)
                    <x-live-action-strip :action="$activeAction" :site="$site" :stateLabel="$primaryStateLabel" />
                @endif
            </div>

            @if ($hasPendingEnv && $pendingEnvChangeCount > 0)
                <x-lifna::alert tone="warning" :title="$pendingEnvChangeCount . ' variable ' . Str::plural('change', $pendingEnvChangeCount) . ' waiting for the next release'" :live="false">
                    {{ implode(', ', array_merge($envDiff['added'], $envDiff['changed'], $envDiff['removed'])) }}
                    @if ($canEdit)
                        <x-slot:actions><x-lifna::button size="sm" variant="secondary" :href="$settingsLink('variables')">Review in Variables and
                                secrets</x-lifna::button></x-slot:actions>
                    @endif
                </x-lifna::alert>
            @endif

            <section aria-labelledby="activity-h">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
                    <h2 id="activity-h" class="text-sm font-semibold text-fg">Recent activity</h2>
                    <x-lifna::link :href="route('actions.index', $site->slug)" class="text-sm">All activity</x-lifna::link>
                </div>
                <div data-deployment-queue data-poll-url="{{ route('deployments.queue-status', [$site->slug, $env->slug]) }}">
                    @include('environments.partials.deployment-queue', [
                        'queued' => $queued,
                        'deployInProgress' => $hasActiveAction && $activeAction->type === 'deploy',
                    ])
                </div>
                <div class="divide-y divide-line rounded-card border border-line bg-surface px-4">
                    @forelse ($activity as $entry)
                        @include('environments.partials.activity-row', ['action' => $entry['action'], 'runs' => $entry['runs']])
                    @empty
                        <x-lifna::empty-state icon="lucide:activity" title="No activity yet" description="Deploys, copies and cron runs show up here." />
                    @endforelse
                </div>
            </section>

            @if ($canEdit)
                <section id="database" aria-labelledby="database-h" class="scroll-mt-24">
                    <h2 id="database-h" class="text-sm font-semibold text-fg">Database console</h2>
                    <p class="mb-3 text-xs text-fg-muted">Runs SQL against {{ $env->label() }}'s own database. Every query is recorded in the activity log.</p>
                    <x-lifna::card>
                        @include('environments.partials.db-console-content', compact('site', 'env'))
                    </x-lifna::card>
                </section>

                <section id="copy-data" aria-labelledby="copy-h" class="scroll-mt-24">
                    <h2 id="copy-h" class="text-sm font-semibold text-fg">Copy data</h2>
                    <p class="mb-3 text-xs text-fg-muted">Copy code, the database or files from another environment into {{ $env->label() }}.</p>
                    <x-lifna::card>
                        @if (filled($syncWarning))
                            <x-lifna::alert tone="warning" :live="false" class="mb-4">
                                {{ $syncWarning }}
                                <x-slot:actions>
                                    <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}">
                                        @csrf
                                        <input type="hidden" name="source" value="{{ $syncSource }}">
                                        <input type="hidden" name="mode" value="{{ $syncMode }}">
                                        <input type="hidden" name="confirmed" value="1">
                                        <x-lifna::button size="sm" variant="warning" type="submit">I understand, copy it</x-lifna::button>
                                    </form>
                                </x-slot:actions>
                            </x-lifna::alert>
                        @endif
                        <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" @class(['hidden' => filled($syncWarning), 'space-y-4'])>
                            @csrf
                            <div class="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <x-lifna::label for="sync-source">Copy from</x-lifna::label>
                                    <x-lifna::select id="sync-source" name="source">
                                        @foreach ($environments->where('id', '!=', $env->id) as $other)
                                            <option value="{{ $other->slug }}">{{ $other->label() }}</option>
                                        @endforeach
                                    </x-lifna::select>
                                </div>
                                <div>
                                    <x-lifna::label for="sync-mode">What to copy</x-lifna::label>
                                    <x-lifna::select id="sync-mode" name="mode">
                                        <option value="full">Code, database and files</option>
                                        <option value="data">Database and files only</option>
                                        <option value="code">Code (Composer) only</option>
                                    </x-lifna::select>
                                </div>
                            </div>
                            <p class="text-xs text-fg-muted">
                                @if ($env->isProduction())
                                    Copying into Production can overwrite live code, the database or files. Check the source first.
                                @else
                                    Copying from Production may bring personal data into {{ $env->label() }}. Remove it afterwards under Environment settings.
                                @endif
                            </p>
                            <div class="flex justify-end">
                                <x-lifna::button type="submit" icon="lucide:copy"
                                    :disabled="$hasActiveAction">{{ $hasActiveAction ? 'Working…' : 'Copy into ' . $env->label() }}</x-lifna::button>
                            </div>
                        </form>
                    </x-lifna::card>
                </section>
            @endif

            @include('environments.partials.show-settings')
        </div>

        @include('environments.partials.show-aside')
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const actionSlot = document.querySelector('[data-live-action-slot]');

            document.addEventListener('lifna:action-complete', () => window.location.reload());

            const showDeployInProgress = () => {
                const primaryButton = document.querySelector('[data-primary-deploy-form] button[type="submit"]');
                if (primaryButton) {
                    primaryButton.setAttribute('disabled', 'disabled');
                    primaryButton.innerHTML = '<iconify-icon icon="lucide:loader-2" class="text-base animate-spin"></iconify-icon> Deploying…';
                }
                document.querySelectorAll('[data-deployment-queue] [data-deploy-form] button[type="submit"]').forEach(button => {
                    button.setAttribute('disabled', 'disabled');
                    button.textContent = 'Deploy in progress';
                });
            };

            // Delegated because the queued-deploy card is re-rendered by the queue poller.
            document.addEventListener('submit', async event => {
                const deployForm = event.target.closest?.('[data-deploy-form]');
                if (!deployForm || !actionSlot) return;
                event.preventDefault();

                const button = deployForm.querySelector('button[type="submit"]');
                const originalContent = button?.innerHTML;
                button?.setAttribute('disabled', 'disabled');

                try {
                    const response = await fetch(deployForm.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
                        },
                    });
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Could not queue the deployment.');

                    actionSlot.innerHTML = payload.status_html;
                    actionSlot.hidden = false;
                    const panel = actionSlot.querySelector('[data-live-action]');
                    showDeployInProgress();
                    panel?.scrollIntoView({
                        block: 'nearest',
                        behavior: 'smooth'
                    });
                    panel?.focus({
                        preventScroll: true
                    });
                    window.lifnaPollLiveAction?.(panel);
                } catch (error) {
                    button?.removeAttribute('disabled');
                    if (button && originalContent) button.innerHTML = originalContent;
                    window.alert(error instanceof Error ? error.message : 'Could not queue the deployment.');
                }
            });

            const adminLoginForm = document.querySelector('[data-admin-login-form]');
            adminLoginForm?.addEventListener('submit', async event => {
                event.preventDefault();

                const targetTab = window.open('', '_blank');
                if (targetTab) {
                    targetTab.opener = null;
                }
                const token = document.querySelector('meta[name="csrf-token"]')?.content;

                try {
                    const response = await fetch(adminLoginForm.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': token,
                        },
                    });
                    const payload = await response.json();

                    if (!response.ok || !payload.url) {
                        throw new Error(payload.message || 'Could not create a Drupal admin login link.');
                    }

                    if (targetTab) {
                        targetTab.location.replace(payload.url);
                    } else {
                        window.location.href = payload.url;
                    }
                } catch (error) {
                    const message = error instanceof Error ? error.message : 'Could not create a Drupal admin login link.';
                    if (targetTab) {
                        const paragraph = targetTab.document.createElement('p');
                        paragraph.style.cssText = 'font-family: system-ui, sans-serif; padding: 2rem;';
                        paragraph.textContent = message;
                        targetTab.document.body.replaceChildren(paragraph);
                    } else {
                        window.alert(message);
                    }
                }
            });

            document.querySelectorAll('[data-copy-command]').forEach(button => {
                button.addEventListener('click', async () => {
                    try {
                        await navigator.clipboard.writeText(button.dataset.copyCommand || '');
                        button.setAttribute('aria-label', 'Command copied');
                        button.innerHTML = '<iconify-icon icon="lucide:check" class="text-base"></iconify-icon>';
                        window.setTimeout(() => {
                            button.setAttribute('aria-label', 'Copy command');
                            button.innerHTML = '<iconify-icon icon="lucide:copy" class="text-base"></iconify-icon>';
                        }, 1500);
                    } catch (error) {
                        window.alert('Could not copy the command.');
                    }
                });
            });

            const queue = document.querySelector('[data-deployment-queue]');
            if (!queue) return;

            let pollTimer;

            const scheduleQueueRefresh = () => {
                window.clearTimeout(pollTimer);
                pollTimer = window.lifnaWhenAwake(refreshQueue, 5000);
            };

            const refreshQueue = async () => {
                try {
                    const response = await fetch(queue.dataset.pollUrl, {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'Accept': 'text/html',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    if (response.ok) {
                        const html = await response.text();
                        if (queue.innerHTML.trim() !== html.trim()) {
                            queue.innerHTML = html;
                        }
                    }
                } catch (error) {
                    // Keep the current queue visible and try again on the next interval.
                }

                scheduleQueueRefresh();
            };

            document.addEventListener('visibilitychange', () => {
                if (document.hidden) {
                    window.clearTimeout(pollTimer);
                } else {
                    refreshQueue();
                }
            });

            refreshQueue();
        });
    </script>

    @includeWhen($canEdit && $shellTokens->isConfigured(), 'environments.partials.shell-modal')
    @include('sites.partials.auto-refresh')
</x-app-layout>
