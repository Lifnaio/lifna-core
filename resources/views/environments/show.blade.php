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
    $queued = $env->queuedDeployments()->with('triggeredBy')->get();
    $actions = $env
        ->actions()
        ->with(['user', 'environment', 'site'])
        ->take(6)
        ->get();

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
    $deployModeTarget = $isManualDeploy ? 'auto' : 'manual';
    $deployModeToggleLabel = $isManualDeploy ? 'automatic' : 'manual';
    $deployModeCopyStart = $isManualDeploy ? 'Pushes to' : 'Every push to';
    $deployModeCopyEnd = $isManualDeploy ? 'queue here.' : 'deploys.';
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
    $showEnvironmentManagement = !$env->isProduction();
    $hasCustomDomain = filled($env->custom_domain);
    $dnsTone = ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$env->domain_status] ?? 'neutral';
    $sslTone = ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$env->ssl_status] ?? 'neutral';
    $customDomainTarget = parse_url($env->url, PHP_URL_HOST);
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

    $tabBase =
        'inline-flex min-h-11 items-center border-b-2 px-3 text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500';
    $tabActive = 'border-purple-700 text-purple-700';
    $tabInactive = 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-900';
    $quickButton =
        'inline-flex items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white px-3.5 py-2 text-sm font-semibold text-slate-900 shadow-sm transition-colors hover:border-slate-300 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500 disabled:cursor-not-allowed disabled:opacity-50';
    $quickPrimary =
        'inline-flex items-center justify-center gap-2 rounded-lg bg-purple-700 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-purple-900/15 transition-colors hover:bg-purple-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500 disabled:cursor-not-allowed disabled:opacity-50';
@endphp

<x-app-layout :title="$env->name . ' environment'" :currentSite="$site" :topChrome="false">
    @if ($isWorking && !$hasActiveAction)
        <script>
            window.lifnaAutoRefreshSeconds = 8;
        </script>
    @endif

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

    @include('environments.partials.feature-modal')

    <div class="space-y-5">
        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
            <div class="grid gap-5 lg:grid-cols-[1fr,auto] lg:items-end">
                <div class="min-w-0">
                    <nav class="mb-3 flex items-center gap-1.5 text-sm font-medium text-slate-500" aria-label="Breadcrumb">
                        <a href="{{ route('sites.show', $site->slug) }}" class="truncate hover:text-purple-700">{{ $site->name }}</a>
                        <iconify-icon icon="lucide:chevron-right" class="text-base text-slate-400"></iconify-icon>
                        <span class="truncate">{{ $env->name }}</span>
                    </nav>
                    <h1 class="text-[26px] leading-8 font-semibold tracking-tight text-slate-950">{{ ucfirst($env->type) }} environment</h1>
                    <div class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-2 text-sm text-slate-500">
                        <x-badge :tone="$statusTone" :pulse="$isWorking">{{ ucfirst($env->status) }}</x-badge>
                        <code class="rounded-lg bg-slate-100 px-2 py-1 font-mono text-sm text-slate-600">{{ $env->slug }}</code>
                        @if ($lastCheckedAt)
                            <span>last checked {{ $lastCheckedAt->format('H:i M j, Y') }}</span>
                        @endif
                        <span>branch <code class="rounded-lg bg-slate-100 px-2 py-1 font-mono text-sm text-slate-600">{{ $env->branch }}</code></span>
                    </div>
                </div>

                <div class="flex flex-wrap gap-3 lg:justify-end">
                    @if ($env->server_path)
                        <a href="{{ route('environments.open', [$site->slug, $env->slug]) }}" target="_blank" rel="noopener" class="{{ $quickButton }}">
                            <iconify-icon icon="lucide:external-link" class="text-base"></iconify-icon>
                            Open site
                        </a>
                    @endif
                    <a href="#sync-data" class="{{ $quickButton }}">
                        <iconify-icon icon="lucide:copy" class="text-base"></iconify-icon>
                        Clone data
                    </a>
                    <button form="clear-cache-{{ $env->slug }}" type="submit" class="{{ $quickButton }}" @disabled($hasActiveAction)>
                        <iconify-icon icon="lucide:eraser" class="text-base"></iconify-icon>
                        Clear caches
                    </button>
                    <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $env->slug]) }}" data-deploy-form data-primary-deploy-form>
                        @csrf
                        <button type="submit" class="{{ $quickPrimary }}" @disabled($hasActiveAction)>
                            @if ($hasActiveAction)
                                <iconify-icon icon="lucide:loader-2" class="text-base animate-spin"></iconify-icon>
                            @else
                                <iconify-icon icon="lucide:rocket" class="text-base"></iconify-icon>
                            @endif
                            {{ $primaryActionLabel }}
                        </button>
                    </form>
                </div>
            </div>
        </section>

        <div class="overflow-x-auto border-b border-slate-200">
            <nav class="flex min-w-max gap-4" aria-label="Environment sections">
                <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" aria-current="page"
                    class="{{ $tabBase }} {{ $tabActive }}">Overview</a>
                @if ($site->git_repository_url)
                    <a href="{{ $site->git_repository_url }}" target="_blank" rel="noopener" aria-label="Open GitHub repository in a new tab"
                        class="{{ $tabBase }} {{ $tabInactive }}">
                        GitHub
                        <iconify-icon icon="lucide:external-link" class="text-sm"></iconify-icon>
                    </a>
                @else
                    <span class="{{ $tabBase }} {{ $tabInactive }}">GitHub</span>
                @endif
                <a href="{{ route('environments.db-console', [$site->slug, $env->slug]) }}"
                    data-feature-modal-url="{{ route('environments.db-console', [$site->slug, $env->slug]) }}"
                    data-feature-modal-title="Database console — {{ $env->name }}" class="{{ $tabBase }} {{ $tabInactive }}">
                    Database &amp; files
                </a>
                <a href="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
                    data-feature-modal-url="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
                    data-feature-modal-title="Drupal logs — {{ $env->name }}" class="{{ $tabBase }} {{ $tabInactive }}">
                    Logs
                </a>
                <a href="{{ route('backups.index', [$site->slug, $env->slug]) }}"
                    data-feature-modal-url="{{ route('backups.index', [$site->slug, $env->slug]) }}" data-feature-modal-title="Backups — {{ $env->name }}"
                    class="{{ $tabBase }} {{ $tabInactive }}">
                    Backups
                </a>
                <a href="{{ route('security-updates.index', $site->slug) }}" data-feature-modal-url="{{ route('security-updates.index', $site->slug) }}"
                    data-feature-modal-title="Drupal updates — {{ $site->name }}" class="{{ $tabBase }} {{ $tabInactive }}">Security</a>
            </nav>
        </div>

        <div class="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr),340px]">
            <div class="space-y-5 min-w-0">
                <div data-live-action-slot>
                    @if ($hasActiveAction)
                        <x-live-action-strip :action="$activeAction" :site="$site" :stateLabel="$primaryStateLabel" />
                    @endif
                </div>

                <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
                    <div class="flex flex-col gap-3 border-b border-slate-200 p-5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="text-xl font-semibold tracking-tight text-slate-950">Recent activity</h2>
                            <p class="mt-1 text-sm text-slate-500">
                                {{ $isManualDeploy ? 'Manual production deploys wait here until approved.' : 'Deploys run automatically when changes land on this branch.' }}
                            </p>
                        </div>
                        @if ($hasPendingEnv)
                            <x-badge tone="warning">{{ $pendingEnvChangeCount }} staged</x-badge>
                        @else
                            <x-badge :tone="$deployModeTone">{{ $deployModeLabel }}</x-badge>
                        @endif
                    </div>

                    <div class="space-y-1 p-5">
                        @if ($hasPendingEnv)
                            <div class="mb-1 rounded-2xl border border-dashed border-slate-300 bg-slate-50 p-4">
                                <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                                    <div class="min-w-0">
                                        <p class="text-base font-bold text-slate-950">Environment variable updated</p>
                                        <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-500">
                                            @foreach ($envDiff['added'] as $key)
                                                <span>+ {{ $key }}</span>
                                            @endforeach
                                            @foreach ($envDiff['changed'] as $key)
                                                <span>{{ $key }}</span>
                                            @endforeach
                                            @foreach ($envDiff['removed'] as $key)
                                                <span>- {{ $key }}</span>
                                            @endforeach
                                        </p>
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" data-feature-modal-url="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
                                            data-feature-modal-title="Environment variables — {{ $env->name }}" class="{{ $quickButton }}">
                                            View diff
                                        </button>
                                        <form method="POST" action="{{ route('environments.apply-pending-env-vars', [$site->slug, $env->slug]) }}">
                                            @csrf
                                            <button type="submit" class="{{ $quickPrimary }}" @disabled($hasActiveAction)>Deploy staged change</button>
                                        </form>
                                        <form method="POST" action="{{ route('environments.discard-pending-env-vars', [$site->slug, $env->slug]) }}"
                                            onsubmit="return confirm('Discard staged env var changes?')">
                                            @csrf
                                            <button type="submit" class="{{ $quickButton }}" @disabled($hasActiveAction)>Discard</button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        @endif

                        <div data-deployment-queue data-poll-url="{{ route('deployments.queue-status', [$site->slug, $env->slug]) }}">
                            @include('environments.partials.deployment-queue', [
                                'queued' => $queued,
                                'deployInProgress' => $hasActiveAction && $activeAction->type === 'deploy',
                            ])
                        </div>

                        <div class="divide-y divide-slate-100">
                            @forelse ($actions->reject(fn ($action) => $action->id === $activeActionId) as $action)
                                @php
                                    $actionTone = $action->tone;
                                    $dotClass = match ($actionTone) {
                                        'failed' => 'bg-red-500 ring-red-100',
                                        'running' => 'bg-purple-600 ring-purple-100',
                                        'warning' => 'bg-amber-500 ring-amber-100',
                                        'success' => 'bg-emerald-500 ring-emerald-100',
                                        default => 'bg-slate-400 ring-slate-100',
                                    };
                                    $metadata = $action->metadata ?? [];
                                    $commitHash = is_string($metadata['commit_hash'] ?? null) ? substr($metadata['commit_hash'], 0, 10) : null;
                                    $bodyText = $action->message && $action->message !== $action->activity_title ? $action->message : null;
                                @endphp
                                <div class="grid gap-3 py-4 sm:grid-cols-[44px,minmax(0,1fr)] sm:items-start">
                                    <div class="hidden pt-2 sm:flex sm:justify-center">
                                        <span class="h-3 w-3 rounded-full ring-8 {{ $dotClass }}"></span>
                                    </div>
                                    <div class="min-w-0">
                                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                            <div class="flex min-w-0 items-center gap-2">
                                                <span class="h-3 w-3 flex-shrink-0 rounded-full ring-8 sm:hidden {{ $dotClass }}"></span>
                                                <p class="font-semibold text-slate-950">{{ $action->activity_title }}</p>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                                                <a href="{{ route('actions.show', [$site->slug, $action->id]) }}"
                                                    class="inline-flex items-center gap-1 text-sm font-semibold {{ $actionTone === 'failed' ? 'text-red-700 hover:text-red-900' : 'text-slate-700 hover:text-slate-950' }}">
                                                    <iconify-icon icon="lucide:file-text" class="text-sm"></iconify-icon>
                                                    {{ $actionTone === 'failed' ? 'View technical log' : 'Build logs' }}
                                                </a>
                                                @if ($actionTone === 'failed' && in_array($action->type, ['deploy', 'sync', 'cache_clear', 'cron', 'provision'], true))
                                                    <form method="POST" action="{{ route('actions.retry', [$site->slug, $action->id]) }}">
                                                        @csrf
                                                        <button type="submit"
                                                            class="inline-flex items-center gap-1 text-sm font-semibold text-purple-700 hover:text-purple-900">
                                                            <iconify-icon icon="lucide:rotate-cw" class="text-sm"></iconify-icon>
                                                            Retry
                                                        </button>
                                                    </form>
                                                @elseif ($commitHash)
                                                    <span class="text-slate-300">|</span>
                                                    <span class="inline-flex items-center gap-1 text-sm font-semibold text-slate-700">
                                                        <iconify-icon icon="lucide:file-diff" class="text-sm"></iconify-icon>
                                                        Diff
                                                    </span>
                                                @endif
                                            </div>
                                        </div>
                                        <p class="mt-1 text-sm text-slate-500">
                                            @if ($commitHash)
                                                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-600">{{ $commitHash }}</code>
                                            @endif
                                            @if ($bodyText)
                                                {{ $bodyText }},
                                            @endif
                                            {{ $action->created_at->diffForHumans() }}
                                        </p>
                                    </div>
                                </div>
                            @empty
                                <x-empty-state icon="lucide:activity" title="No activity yet"
                                    description="Deploys, syncs, and cron runs will appear here." />
                            @endforelse
                        </div>
                    </div>
                </section>

                <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                    <div class="flex flex-col gap-3 border-b border-slate-200 p-5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="text-xl font-semibold tracking-tight text-slate-950">Connection info</h2>
                            <p class="mt-1 text-sm text-slate-500">Connection commands and runtime details for this environment.</p>
                        </div>
                        <x-badge tone="neutral">Technical</x-badge>
                    </div>
                    <div class="grid gap-4 bg-slate-50 p-5 lg:grid-cols-[minmax(0,1fr),220px]">
                        <div class="space-y-2 font-mono text-sm leading-6 text-slate-700">
                            @foreach (['git clone ' . ($site->git_remote_url ?: 'ssh://git@lifna/' . $site->slug . '.git'), 'ssh lifna@' . $env->slug . '.' . $site->slug, 'drush @' . $env->slug . ' status'] as $command)
                                <div class="flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2">
                                    <code class="min-w-0 flex-1 break-all">{{ $command }}</code>
                                    <button type="button" data-copy-command="{{ $command }}"
                                        class="shrink-0 rounded p-1 text-slate-500 hover:bg-slate-100 hover:text-slate-900" aria-label="Copy command">
                                        <iconify-icon icon="lucide:copy" class="text-base"></iconify-icon>
                                    </button>
                                </div>
                            @endforeach
                        </div>
                        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm lg:grid-cols-1">
                            <div>
                                <dt class="text-slate-500">Database</dt>
                                <dd class="mt-0.5 font-medium text-slate-900">MariaDB</dd>
                            </div>
                            <div>
                                <dt class="text-slate-500">PHP</dt>
                                <dd class="mt-0.5 font-medium text-slate-900">{{ $env->php_version ?: $site->php_version }}</dd>
                            </div>
                            <div>
                                <dt class="text-slate-500">Redis</dt>
                                <dd class="mt-0.5 font-medium text-slate-900">Off</dd>
                            </div>
                            <div>
                                <dt class="text-slate-500">Email</dt>
                                <dd class="mt-0.5 font-medium text-slate-900">Lifna relay</dd>
                            </div>
                        </dl>
                    </div>
                </section>

                <section id="sync-data" class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="mb-5">
                        <h2 class="text-xl font-semibold tracking-tight text-slate-950">Clone data</h2>
                        <p class="mt-1 text-sm text-slate-500">Pull code, database, or files from another environment into this one.</p>
                    </div>
                    @if (filled($syncWarning))
                        <div class="mb-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                            <div class="flex items-start gap-2">
                                <iconify-icon icon="lucide:alert-triangle" class="mt-0.5 flex-shrink-0 text-lg text-amber-700"></iconify-icon>
                                <div class="flex-1">{{ $syncWarning }}</div>
                            </div>
                            <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" class="mt-3">
                                @csrf
                                <input type="hidden" name="source" value="{{ $syncSource }}">
                                <input type="hidden" name="mode" value="{{ $syncMode }}">
                                <input type="hidden" name="confirmed" value="1">
                                <x-button variant="warning" size="sm">I understand — proceed with sync</x-button>
                            </form>
                        </div>
                    @endif
                    <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}"
                        class="{{ filled($syncWarning) ? 'hidden' : 'space-y-4' }}">
                        @csrf
                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block">
                                <span class="text-sm font-semibold text-slate-700">Source environment</span>
                                <select name="source"
                                    class="mt-1 w-full rounded-xl border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                    {!! $syncSourceOptions !!}
                                </select>
                            </label>
                            <label class="block">
                                <span class="text-sm font-semibold text-slate-700">Sync type</span>
                                <select name="mode"
                                    class="mt-1 w-full rounded-xl border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                    <option value="full">Code, database &amp; files</option>
                                    <option value="data">Database &amp; files only</option>
                                    <option value="code">Code (composer) only</option>
                                </select>
                            </label>
                        </div>
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                            @if ($env->isProduction())
                                Cloning data into production can overwrite live code, database, or files. Review the source before continuing.
                            @else
                                Syncing data from production may copy personal data to this environment.
                            @endif
                        </div>
                        <div class="flex justify-end">
                            <button type="submit" class="{{ $quickPrimary }}" @disabled($hasActiveAction)>
                                <iconify-icon icon="lucide:copy" class="text-base"></iconify-icon>
                                {{ $hasActiveAction ? 'Working…' : 'Clone environment data' }}
                            </button>
                        </div>
                    </form>
                </section>
            </div>

            <aside class="space-y-5">
                <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-xl font-bold tracking-tight text-slate-950">Environment health</h2>
                            <p class="mt-1 text-sm text-slate-500">{{ ucfirst($env->type) }} · {{ $env->branch }}</p>
                        </div>
                        <x-badge :tone="$statusTone" :pulse="$isWorking">{{ ucfirst($env->status) }}</x-badge>
                    </div>

                    <dl class="mt-5 grid grid-cols-2 gap-x-5 gap-y-4 text-sm">
                        <div>
                            <dt class="text-slate-500">PHP</dt>
                            <dd class="mt-1 font-semibold text-slate-950">{{ $env->php_version ?: $site->php_version }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Database</dt>
                            <dd class="mt-1 font-semibold text-slate-950">MariaDB</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Last deploy</dt>
                            <dd class="mt-1 font-semibold text-slate-950">{{ $env->last_deploy_at ? $env->last_deploy_at->diffForHumans() : 'None yet' }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Last backup</dt>
                            <dd class="mt-1 font-semibold text-slate-950">{{ $lastBackup ? $lastBackup->created_at->diffForHumans() : 'None yet' }}</dd>
                        </div>
                    </dl>

                    <ul class="mt-5 space-y-3 border-t border-slate-100 pt-5 text-sm">
                        <li class="flex items-start gap-3">
                            <x-status-dot tone="{{ $backupTone }}" />
                            <span class="text-slate-700">{{ $backupMessage }}</span>
                        </li>
                        <li class="flex items-start gap-3">
                            <x-status-dot tone="{{ $failedDeployTone }}" />
                            <span class="text-slate-700">{{ $failedDeployMessage }}</span>
                        </li>
                        <li class="flex items-start gap-3">
                            <x-status-dot tone="{{ $securityUpdatesTone }}" />
                            <span class="text-slate-700">{{ $securityUpdatesMessage }}</span>
                        </li>
                    </ul>

                    @if ($showHealthMessage)
                        <div class="mt-4 rounded-2xl bg-slate-50 px-4 py-3 text-sm text-slate-600">
                            <p class="font-semibold text-slate-700">Last health check</p>
                            <p class="mt-1">{{ $healthMessage }}</p>
                        </div>
                    @endif
                    @if ($showCurrentError)
                        <div class="mt-4 rounded-2xl border border-red-200 bg-red-50 px-4 py-3">
                            <p class="text-sm font-semibold text-red-700">Current issue</p>
                            <p class="mt-1 line-clamp-3 text-sm text-slate-700">{{ $currentErrorMessage }}</p>
                            @if ($showLastErrorLink)
                                <a href="{{ $lastErrorUrl }}" class="mt-2 inline-block text-sm font-semibold text-purple-700 hover:text-purple-900">
                                    <span>View error log</span>
                                </a>
                            @endif
                        </div>
                    @endif
                </section>

                <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-xl font-bold tracking-tight text-slate-950">Deployment mode</h2>
                            <p class="mt-1 text-sm text-slate-500">
                                {{ $deployModeCopyStart }} <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs">{{ $env->branch }}</code>
                                {{ $deployModeCopyEnd }}
                            </p>
                        </div>
                        <x-badge :tone="$deployModeTone">{{ $deployModeLabel }}</x-badge>
                    </div>
                    <form method="POST" action="{{ route('deployments.deploy-mode', [$site->slug, $env->slug]) }}" class="mt-4">
                        @csrf
                        <input type="hidden" name="deploy_mode" value="{{ $deployModeTarget }}">
                        <button type="submit" class="{{ $quickButton }} w-full">Switch to {{ $deployModeToggleLabel }}</button>
                    </form>
                </section>

                <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-xl font-bold tracking-tight text-slate-950">Tools</h2>
                            <p class="mt-1 text-sm text-slate-500">Runtime utilities for this environment.</p>
                        </div>
                        @if ($envCount > 0)
                            <x-badge tone="purple">{{ $envCount }} vars</x-badge>
                        @endif
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <button form="run-cron-{{ $env->slug }}" type="submit" class="{{ $quickButton }}" @disabled($hasActiveAction)>
                            <span>Run cron</span>
                        </button>
                        <button type="button" data-feature-modal-url="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Environment variables — {{ $env->name }}" class="{{ $quickButton }}">
                            Variables
                        </button>
                        <button type="button" data-shell-open data-start-url="{{ route('environments.shell-start', [$site->slug, $env->slug]) }}"
                            data-env-name="{{ $env->name }}" data-is-prod="{{ $env->isProduction() ? '1' : '0' }}" class="{{ $quickButton }}">
                            Shell
                        </button>
                        <button form="admin-login-{{ $env->slug }}" type="submit" class="{{ $quickButton }}" @disabled($hasActiveAction || !$env->server_path)>
                            Admin login
                        </button>
                    </div>
                </section>

                @if ($showEnvironmentManagement)
                    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                        <h2 class="text-xl font-bold tracking-tight text-slate-950">Custom domain</h2>
                        @if ($hasCustomDomain)
                            <code class="mt-4 block truncate rounded-xl bg-slate-100 px-3 py-2 text-sm text-slate-700">{{ $env->custom_domain }}</code>
                            <div class="mt-3 flex flex-wrap gap-1.5">
                                <x-badge :tone="$dnsTone">DNS {{ ucfirst($env->domain_status) }}</x-badge>
                                <x-badge :tone="$sslTone">SSL {{ ucfirst($env->ssl_status) }}</x-badge>
                            </div>
                            @if ($env->domain_status !== 'verified')
                                <div class="mt-3 space-y-2">
                                    <p class="text-xs text-slate-600">Add this CNAME at your registrar:</p>
                                    <code class="block break-all rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">CNAME
                                        {{ $env->custom_domain }} -> {{ $customDomainTarget }}</code>
                                    @if (filled($env->domain_check_error))
                                        <p class="text-xs text-red-600">{{ $env->domain_check_error }}</p>
                                    @endif
                                    <form method="POST" action="{{ route('environments.domain.verify', [$site->slug, $env->slug]) }}">
                                        @csrf
                                        <x-button variant="ghost" size="sm">Verify now</x-button>
                                    </form>
                                </div>
                            @endif
                            <form method="POST" action="{{ route('environments.domain.remove', [$site->slug, $env->slug]) }}"
                                class="mt-4 border-t border-slate-100 pt-4" onsubmit="return confirm('Remove custom domain from this branch?')">
                                @csrf @method('DELETE')
                                <button type="submit" class="text-sm font-semibold text-red-700 hover:text-red-900">Remove domain</button>
                            </form>
                        @else
                            <p class="mt-1 text-sm text-slate-500">Add a per-branch URL for testing or stakeholder review.</p>
                            <form method="POST" action="{{ route('environments.domain', [$site->slug, $env->slug]) }}" class="mt-4 space-y-3">
                                @csrf
                                <input type="text" name="custom_domain" placeholder="staging.example.com" required
                                    class="w-full rounded-xl border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                <button type="submit" class="{{ $quickPrimary }} w-full">Add domain</button>
                            </form>
                        @endif
                    </section>

                    <section class="rounded-xl border border-red-200 bg-red-50 p-5 shadow-sm shadow-red-100/70">
                        <h2 class="text-xl font-bold tracking-tight text-red-950">Danger zone</h2>
                        <div class="mt-4 space-y-2">
                            <form method="POST" action="{{ route('environments.sanitize', [$site->slug, $env->slug]) }}"
                                onsubmit="return confirm('Sanitize {{ $env->name }}? This scrubs PII from the database. Cannot be undone.')">
                                @csrf
                                <x-button variant="secondary" size="sm" icon="lucide:shield-check" class="w-full">Sanitize database</x-button>
                            </form>
                            <form method="POST" action="{{ route('environments.destroy', [$site->slug, $env->slug]) }}"
                                onsubmit="return confirm('Delete this environment? This cannot be undone.')">
                                @csrf @method('DELETE')
                                <x-button variant="danger" size="sm" icon="lucide:trash-2" class="w-full">Delete environment</x-button>
                            </form>
                        </div>
                    </section>
                @endif
            </aside>
        </div>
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
                if (!document.hidden) {
                    pollTimer = window.setTimeout(refreshQueue, 5000);
                }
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

    @include('environments.partials.shell-modal')
    @include('components.action-log-modal')
</x-app-layout>
