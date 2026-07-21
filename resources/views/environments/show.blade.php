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
    $queued = $env->queuedDeployments()->with('triggeredBy')->get();
    $buildCommands = $site->buildCommands()->get();
    $environmentTypeOptions = [
        'production' => 'Production',
        'development' => 'Development',
        'preview' => 'Preview',
    ];
    $actions = $env
        ->actions()
        ->with(['user', 'environment'])
        ->take(5)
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
    $lastBackup = $env->actions()->where('type', 'backup')->where('status', 'success')->latest('id')->first();
    $failedDeploysIn24h = $env
        ->actions()
        ->where('type', 'deploy')
        ->where('status', 'failed')
        ->where('created_at', '>=', now()->subDay())
        ->count();
    $isManualDeploy = $env->isManualDeploy();
    $deployModeTone = $isManualDeploy ? 'warning' : 'success';
    $deployModeLabel = $isManualDeploy ? 'Manual' : 'Automatic';
    $deployModeTarget = $isManualDeploy ? 'auto' : 'manual';
    $deployModeToggleLabel = $isManualDeploy ? 'automatic' : 'manual';
    $deployModeCopyStart = $isManualDeploy ? 'Pushes to' : 'Every push to';
    $deployModeCopyEnd = $isManualDeploy ? 'queue here.' : 'deploys.';
    $autoSecurityUpdatesEnabled = $site->auto_security_updates ?? true;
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
    $lastErrorLabel = 'View error log →';
    $showEnvironmentManagement = !$env->isProduction();
    $environmentManagementClass = $showEnvironmentManagement ? 'space-y-5' : 'hidden';
    $hasCustomDomain = filled($env->custom_domain);
    $customDomainExistingClass = $hasCustomDomain ? '' : 'hidden';
    $customDomainEmptyClass = $hasCustomDomain ? 'hidden' : '';
    $customDomainInstructionsClass = $hasCustomDomain && $env->domain_status !== 'verified' ? 'mt-3 space-y-2' : 'hidden';
    $domainErrorClass = filled($env->domain_check_error) ? 'text-xs text-red-600' : 'hidden';
    $dnsTone = ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$env->domain_status] ?? 'neutral';
    $sslTone = ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$env->ssl_status] ?? 'neutral';
    $customDomainTarget = parse_url($env->url, PHP_URL_HOST);
    $syncWarning = session('sync_warning');
    $syncCardClass = $env->isProduction() ? 'hidden' : '';
    $syncWarningClass = filled($syncWarning) ? 'p-4 bg-amber-50 border border-amber-200 rounded-xl text-sm text-amber-900 mb-3' : 'hidden';
    $syncFormClass = filled($syncWarning) ? 'hidden' : 'space-y-3';
    $syncSource = session('sync_source');
    $syncMode = session('sync_mode', 'full');
    $syncSourceOptions = $site->environments
        ->where('slug', '!=', $env->slug)
        ->map(fn($otherEnv) => '<option value="' . e($otherEnv->slug) . '">' . e($otherEnv->name) . '</option>')
        ->implode('');

    $primaryActionLabel = match (true) {
        $env->status === 'deploying' => 'Deploying…',
        $env->status === 'syncing' => 'Syncing…',
        $env->status === 'provisioning' => 'Provisioning…',
        $hasActiveAction && $activeAction->type === 'cron' => 'Running cron…',
        $hasActiveAction && $activeAction->type === 'cache_clear' => 'Clearing cache…',
        $hasActiveAction && $activeAction->type === 'backup' => 'Backing up…',
        $hasActiveAction && $activeAction->type === 'restore' => 'Restoring…',
        $hasActiveAction => 'Working…',
        default => 'Deploy now',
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
<x-app-layout :title="$env->name . ' environment'" :currentSite="$site">
    @if ($isWorking && !$hasActiveAction)
        {{-- Fallback: env is working (deploying/syncing/provisioning) but we
             couldn't find the active action row to poll — reload at a slow
             cadence so the page eventually reflects the new state. The
             live-action-strip handles the typical case via AJAX polling
             with no flicker. --}}
        <script>
            window.lifnaAutoRefreshSeconds = 8;
        </script>
    @endif

    <x-page-header :title="$env->name" icon="lucide:git-branch" :breadcrumbs="[['label' => $site->name, 'url' => route('sites.show', $site->slug)], ['label' => $env->name]]">
        <x-slot:meta>
            <x-badge :tone="$statusTone" :pulse="$isWorking">{{ ucfirst($env->status) }}</x-badge>
            @if ($env->server_path)
                <a href="{{ route('environments.open', [$site->slug, $env->slug]) }}" target="_blank"
                    class="text-purple-700 hover:underline inline-flex items-center gap-1">
                    {{ $env->url }} <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
                </a>
            @else
                <span class="text-slate-500">{{ $env->url }} (not provisioned)</span>
            @endif
            <span>· branch <code class="bg-slate-100 px-1.5 py-0.5 rounded text-xs font-mono">{{ $env->branch }}</code></span>
            @if ($env->source)
                <span>· parent
                    <a href="{{ route('environments.show', [$site->slug, $env->source->slug]) }}"
                        class="text-purple-700 hover:underline">{{ $env->source->name }}</a>
                </span>
            @endif
        </x-slot:meta>
        <x-slot:actions>
            <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $env->slug]) }}">
                @csrf
                <x-button variant="primary" icon="lucide:rocket" :loading="$hasActiveAction" :disabled="$hasActiveAction">{{ $primaryActionLabel }}</x-button>
            </form>
        </x-slot:actions>
    </x-page-header>

    {{-- Environment action navbar --}}
    @php
        $envCount = count($env->getEnvVarsDecrypted());
        $navButton =
            'inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-700 shadow-sm shadow-slate-200/60 transition-colors hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-purple-500/30';
        $menuItem =
            'flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-purple-500/30';
        $disabledMenuItem = 'opacity-50 cursor-not-allowed hover:bg-white';
    @endphp

    {{-- Hidden forms referenced via the form= attribute below --}}
    <form id="clear-cache-{{ $env->slug }}" method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}" class="hidden">@csrf
    </form>
    <form id="run-cron-{{ $env->slug }}" method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}" class="hidden">@csrf
    </form>

    <nav data-env-controls-nav
        class="sticky top-3 z-30 mb-6 rounded-2xl border border-slate-200 bg-white/95 px-3 py-3 shadow-sm shadow-slate-200/80 backdrop-blur"
        aria-label="Environment controls">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-2 text-sm font-semibold text-slate-900">
                <iconify-icon icon="lucide:sliders-horizontal" class="text-slate-500"></iconify-icon>
                Environment controls
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <details data-env-control-menu class="group relative">
                    <summary class="{{ $navButton }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:external-link" class="text-base"></iconify-icon>
                        Quick links
                        <iconify-icon icon="lucide:chevron-down" class="text-base transition-transform group-open:rotate-180"></iconify-icon>
                    </summary>
                    <div class="absolute left-0 top-full z-40 mt-2 w-56 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg shadow-slate-200/80">
                        @if ($env->server_path)
                            <a href="{{ route('environments.open', [$site->slug, $env->slug]) }}" target="_blank" rel="noopener" class="{{ $menuItem }}">
                                <iconify-icon icon="lucide:external-link" class="text-base text-slate-500"></iconify-icon>
                                Open site
                            </a>
                        @endif
                        <a href="{{ route('deployments.index', $site->slug) }}" class="{{ $menuItem }}">
                            <iconify-icon icon="lucide:list" class="text-base text-slate-500"></iconify-icon>
                            Deployments
                        </a>
                    </div>
                </details>

                <details data-env-control-menu class="group relative">
                    <summary class="{{ $navButton }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:wrench" class="text-base"></iconify-icon>
                        Drupal
                        <iconify-icon icon="lucide:chevron-down" class="text-base transition-transform group-open:rotate-180"></iconify-icon>
                    </summary>
                    <div class="absolute left-0 top-full z-40 mt-2 w-60 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg shadow-slate-200/80">
                        <button form="clear-cache-{{ $env->slug }}" type="submit"
                            class="{{ $menuItem }} {{ $hasActiveAction ? $disabledMenuItem : '' }}" @disabled($hasActiveAction)>
                            <iconify-icon icon="lucide:eraser" class="text-base text-slate-500"></iconify-icon>
                            Clear cache
                        </button>
                        <button form="run-cron-{{ $env->slug }}" type="submit"
                            class="{{ $menuItem }} {{ $hasActiveAction ? $disabledMenuItem : '' }}" @disabled($hasActiveAction)>
                            <iconify-icon icon="lucide:clock" class="text-base text-slate-500"></iconify-icon>
                            Run cron
                        </button>
                        <button type="button" data-feature-modal-url="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Drupal logs — {{ $env->name }}" class="{{ $menuItem }}">
                            <iconify-icon icon="lucide:scroll-text" class="text-base text-slate-500"></iconify-icon>
                            Logs
                        </button>
                    </div>
                </details>

                <details data-env-control-menu class="group relative">
                    <summary class="{{ $navButton }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:database" class="text-base"></iconify-icon>
                        Data and access
                        <iconify-icon icon="lucide:chevron-down" class="text-base transition-transform group-open:rotate-180"></iconify-icon>
                    </summary>
                    <div
                        class="absolute left-0 top-full z-40 mt-2 w-64 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lg shadow-slate-200/80 sm:left-auto sm:right-0">
                        <button type="button" data-feature-modal-url="{{ route('environments.db-console', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Database console — {{ $env->name }}" class="{{ $menuItem }}">
                            <iconify-icon icon="lucide:database" class="text-base text-slate-500"></iconify-icon>
                            DB console
                            @if ($env->isProduction())
                                <span class="ml-auto rounded bg-red-100 px-1 py-0.5 text-[10px] font-bold leading-none text-red-700">PROD</span>
                            @endif
                        </button>
                        <button type="button" data-shell-open data-start-url="{{ route('environments.shell-start', [$site->slug, $env->slug]) }}"
                            data-env-name="{{ $env->name }}" data-is-prod="{{ $env->isProduction() ? '1' : '0' }}" class="{{ $menuItem }}">
                            <iconify-icon icon="lucide:terminal" class="text-base text-slate-500"></iconify-icon>
                            Shell
                        </button>
                        <button type="button" data-feature-modal-url="{{ route('backups.index', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Backups — {{ $env->name }}" class="{{ $menuItem }}">
                            <iconify-icon icon="lucide:archive" class="text-base text-slate-500"></iconify-icon>
                            Backups
                        </button>
                        <a href="{{ route('exports.create', [$site->slug, 'environment' => $env->slug]) }}" class="{{ $menuItem }}">
                            <iconify-icon icon="lucide:download" class="text-base text-slate-500"></iconify-icon>
                            Export data
                        </a>
                        <button type="button" data-feature-modal-url="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Environment variables — {{ $env->name }}" class="{{ $menuItem }}">
                            <iconify-icon icon="lucide:key-round" class="text-base text-slate-500"></iconify-icon>
                            Env vars
                            @if ($envCount > 0)
                                <span
                                    class="ml-auto inline-flex min-w-[18px] items-center justify-center rounded-full bg-purple-100 px-1 text-[10px] font-semibold text-purple-800">{{ $envCount }}</span>
                            @endif
                        </button>
                    </div>
                </details>
            </div>
        </div>
    </nav>

    @include('environments.partials.shell-modal')
    @include('environments.partials.feature-modal')

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const nav = document.querySelector('[data-env-controls-nav]');
            if (!nav) return;

            const menus = Array.from(nav.querySelectorAll('[data-env-control-menu]'));
            const closeAll = except => {
                menus.forEach(menu => {
                    if (menu !== except) menu.open = false;
                });
            };

            menus.forEach(menu => {
                menu.addEventListener('toggle', () => {
                    if (menu.open) closeAll(menu);
                });
            });

            document.addEventListener('click', event => {
                if (!nav.contains(event.target)) closeAll();
            });

            document.addEventListener('keydown', event => {
                if (event.key === 'Escape') closeAll();
            });
        });
    </script>

    <div class="grid grid-cols-1 lg:grid-cols-[1fr,320px] gap-6">
        <div class="space-y-5 min-w-0">

            {{-- Live deploy/action status strip — AJAX-polls actions.json,
                 reloads the whole page once when the action completes. --}}
            @if ($hasActiveAction)
                <x-live-action-strip :action="$activeAction" :site="$site" :stateLabel="$primaryStateLabel" />
            @endif

            {{-- Pending env vars banner --}}
            @if ($hasPendingEnv)
                <x-card tone="warning" padding="px-6 pb-5">
                    <div class="flex items-start gap-4">
                        <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center flex-shrink-0">
                            <iconify-icon icon="lucide:settings-2" class="text-amber-700 text-xl"></iconify-icon>
                        </div>
                        <div class="flex-1">
                            <p class="font-semibold text-slate-900">Pending environment variable changes</p>
                            <p class="text-xs text-slate-600 mt-0.5">{{ count($envDiff['added']) }} added · {{ count($envDiff['changed']) }} changed ·
                                {{ count($envDiff['removed']) }} removed. Container restarts on apply.</p>
                            @if ($envDiff['added'] || $envDiff['changed'] || $envDiff['removed'])
                                <div class="mt-2 flex flex-wrap gap-1">
                                    @foreach ($envDiff['added'] as $k)
                                        <x-badge tone="success">+ {{ $k }}</x-badge>
                                    @endforeach
                                    @foreach ($envDiff['changed'] as $k)
                                        <x-badge tone="warning">~ {{ $k }}</x-badge>
                                    @endforeach
                                    @foreach ($envDiff['removed'] as $k)
                                        <x-badge tone="danger">- {{ $k }}</x-badge>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        <div class="flex flex-col gap-1">
                            <form method="POST" action="{{ route('environments.apply-pending-env-vars', [$site->slug, $env->slug]) }}">
                                @csrf
                                <x-button variant="warning" size="sm">Apply &amp; restart</x-button>
                            </form>
                            <form method="POST" action="{{ route('environments.discard-pending-env-vars', [$site->slug, $env->slug]) }}"
                                onsubmit="return confirm('Discard staged env var changes?')">
                                @csrf
                                <x-button variant="ghost" size="sm">Discard</x-button>
                            </form>
                        </div>
                    </div>
                </x-card>
            @endif

            {{-- Queued deploys banner --}}
            @if ($queued->isNotEmpty())
                <x-card tone="warning" padding="px-6 pb-5">
                    <div class="flex items-start gap-4">
                        <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center flex-shrink-0">
                            <iconify-icon icon="lucide:hourglass" class="text-amber-700 text-xl"></iconify-icon>
                        </div>
                        <div class="flex-1">
                            <p class="font-semibold text-slate-900">{{ $queued->count() }} change{{ $queued->count() === 1 ? '' : 's' }} ready to deploy</p>
                            <ul class="mt-2 space-y-0.5 text-slate-600 text-xs">
                                @foreach ($queued->take(5) as $d)
                                    <li>
                                        <code class="font-mono text-slate-500">{{ substr($d->commit_hash ?? '', 0, 7) ?: 'no hash' }}</code>
                                        {{ \Illuminate\Support\Str::limit($d->commit_message ?? $d->branch, 80) }}
                                        <span class="text-slate-400">· {{ $d->created_at->diffForHumans() }}</span>
                                    </li>
                                @endforeach
                                @if ($queued->count() > 5)
                                    <li class="text-slate-400">…and {{ $queued->count() - 5 }} more.</li>
                                @endif
                            </ul>
                        </div>
                        <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $env->slug]) }}">
                            @csrf
                            <x-button variant="warning">Deploy {{ $queued->count() === 1 ? 'now' : $queued->count() . ' changes' }}</x-button>
                        </form>
                    </div>
                </x-card>
            @endif

            <x-card title="Build commands" subtitle="Run project-specific asset or build steps during deploy.">
                <div class="space-y-5">
                    @if ($buildCommands->isNotEmpty())
                        <div class="space-y-3">
                            @foreach ($buildCommands as $buildCommand)
                                @php
                                    $selectedEnvironmentTypes = $buildCommand->environments ?: array_keys($environmentTypeOptions);
                                @endphp
                                <form method="POST" action="{{ route('environments.build-commands.update', [$site->slug, $env->slug, $buildCommand->id]) }}"
                                    class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                                    @csrf
                                    @method('PATCH')
                                    <div class="grid gap-3 lg:grid-cols-[1fr,2fr,88px]">
                                        <label class="block">
                                            <span class="text-xs font-medium text-slate-600">Name</span>
                                            <input type="text" name="name" value="{{ old('name', $buildCommand->name) }}"
                                                class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                        </label>
                                        <label class="block">
                                            <span class="text-xs font-medium text-slate-600">Command</span>
                                            <input type="text" name="command" value="{{ old('command', $buildCommand->command) }}"
                                                class="mt-1 w-full rounded-lg border-slate-300 font-mono text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                        </label>
                                        <label class="block">
                                            <span class="text-xs font-medium text-slate-600">Order</span>
                                            <input type="number" name="order" min="0" max="999"
                                                value="{{ old('order', $buildCommand->order) }}"
                                                class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                        </label>
                                    </div>
                                    <div class="mt-3 flex flex-wrap items-center gap-3">
                                        <input type="hidden" name="enabled" value="0">
                                        <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                            <input type="checkbox" name="enabled" value="1" @checked($buildCommand->enabled)
                                                class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                            Enabled
                                        </label>
                                        @foreach ($environmentTypeOptions as $type => $label)
                                            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                                <input type="checkbox" name="environments[]" value="{{ $type }}" @checked(in_array($type, $selectedEnvironmentTypes, true))
                                                    class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                                {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                    <div class="mt-3 flex flex-wrap justify-end gap-2">
                                        <x-button variant="secondary" size="sm" icon="lucide:save">Save</x-button>
                                    </div>
                                </form>
                                <form method="POST"
                                    action="{{ route('environments.build-commands.destroy', [$site->slug, $env->slug, $buildCommand->id]) }}"
                                    class="-mt-2 flex justify-end" onsubmit="return confirm('Remove this build command?')">
                                    @csrf
                                    @method('DELETE')
                                    <x-button variant="ghost" size="sm" icon="lucide:trash-2">Remove</x-button>
                                </form>
                            @endforeach
                        </div>
                    @endif

                    <form method="POST" action="{{ route('environments.build-commands.store', [$site->slug, $env->slug]) }}"
                        class="rounded-xl border border-dashed border-slate-300 p-4">
                        @csrf
                        <div class="grid gap-3 lg:grid-cols-[1fr,2fr,88px]">
                            <label class="block">
                                <span class="text-xs font-medium text-slate-600">Name</span>
                                <input type="text" name="name" value="{{ old('name', 'Compile theme assets') }}"
                                    class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                            </label>
                            <label class="block">
                                <span class="text-xs font-medium text-slate-600">Command</span>
                                <input type="text" name="command"
                                    value="{{ old('command', 'cd web/themes/custom/settle && npm install && npm run css') }}"
                                    class="mt-1 w-full rounded-lg border-slate-300 font-mono text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                            </label>
                            <label class="block">
                                <span class="text-xs font-medium text-slate-600">Order</span>
                                <input type="number" name="order" min="0" max="999" value="{{ old('order', 10) }}"
                                    class="mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                            </label>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-3">
                            <input type="hidden" name="enabled" value="0">
                            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="enabled" value="1" checked
                                    class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                Enabled
                            </label>
                            @foreach ($environmentTypeOptions as $type => $label)
                                <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" name="environments[]" value="{{ $type }}" @checked($type === $env->type)
                                        class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>
                        <div class="mt-3 flex justify-end">
                            <x-button variant="primary" size="sm" icon="lucide:plus">Add build command</x-button>
                        </div>
                    </form>
                </div>
            </x-card>

            {{-- Sync card --}}
            <div class="{{ $syncCardClass }}">
                <x-card title="Sync data from another environment" subtitle="Pull code, database or files from another env into this one.">
                    <div class="{{ $syncWarningClass }}">
                        <div class="flex items-start gap-2">
                            <iconify-icon icon="lucide:alert-triangle" class="text-amber-700 text-lg flex-shrink-0 mt-0.5"></iconify-icon>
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
                    <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" class="{{ $syncFormClass }}">
                        @csrf
                        <div class="flex items-start gap-3">
                            <div class="w-10 h-10 rounded-full bg-purple-100 flex items-center justify-center flex-shrink-0">
                                <iconify-icon icon="lucide:arrow-down-up" class="text-purple-700 text-xl"></iconify-icon>
                            </div>
                            <div class="flex-1 grid sm:grid-cols-2 gap-3">
                                <label class="block">
                                    <span class="text-xs font-medium text-slate-600">Source environment</span>
                                    <select name="source"
                                        class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                        {!! $syncSourceOptions !!}
                                    </select>
                                </label>
                                <label class="block">
                                    <span class="text-xs font-medium text-slate-600">Sync type</span>
                                    <select name="mode"
                                        class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                        <option value="full">Code, database &amp; files</option>
                                        <option value="data">Database &amp; files only</option>
                                        <option value="code">Code (composer) only</option>
                                    </select>
                                </label>
                            </div>
                        </div>
                        <div class="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-900 flex items-start gap-2">
                            <iconify-icon icon="lucide:alert-triangle" class="text-amber-700 flex-shrink-0 mt-0.5"></iconify-icon>
                            <span>Syncing data from production may copy personal data to this environment.</span>
                        </div>
                        <div class="flex justify-end">
                            <x-button variant="primary" icon="lucide:arrow-down-up"
                                :disabled="$hasActiveAction">{{ $hasActiveAction ? 'Working…' : 'Sync environment' }}</x-button>
                        </div>
                    </form>
                </x-card>
            </div>

            <x-activity-feed :actions="$actions" title="Recent activity" :viewAllUrl="route('deployments.index', $site->slug)" :showFilters="false" :group="false" :excludeActionId="$activeActionId" />
        </div>

        {{-- Right context sidebar --}}
        <aside class="space-y-5">
            <x-card title="Environment summary">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-sm font-semibold text-slate-900">{{ ucfirst($env->type) }}</p>
                        <p class="mt-1 text-xs text-slate-500">Branch <code class="rounded bg-slate-100 px-1 py-0.5">{{ $env->branch }}</code></p>
                    </div>
                    <x-badge :tone="$statusTone" :pulse="$isWorking">{{ ucfirst($env->status) }}</x-badge>
                </div>

                <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                    <div>
                        <dt class="text-xs text-slate-500">PHP</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $site->php_version }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Database</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $site->usesMariadb() ? 'MariaDB' : 'SQLite' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Last deploy</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $env->last_deploy_at ? $env->last_deploy_at->diffForHumans() : 'None yet' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Last backup</dt>
                        <dd class="mt-0.5 font-medium text-slate-900">{{ $lastBackup ? $lastBackup->created_at->diffForHumans() : 'None yet' }}</dd>
                    </div>
                </dl>

                <div class="mt-4 border-t border-slate-100 pt-4">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-900">Deployment</p>
                            <p class="mt-1 text-xs leading-5 text-slate-500">
                                {{ $deployModeCopyStart }} <code class="rounded bg-slate-100 px-1 py-0.5">{{ $env->branch }}</code>
                                {{ $deployModeCopyEnd }}
                            </p>
                        </div>
                        <x-badge tone="{{ $deployModeTone }}">{{ $deployModeLabel }}</x-badge>
                    </div>
                    <form method="POST" action="{{ route('deployments.deploy-mode', [$site->slug, $env->slug]) }}" class="mt-3">
                        @csrf
                        <input type="hidden" name="deploy_mode" value="{{ $deployModeTarget }}">
                        <x-button variant="ghost" size="sm" class="w-full">Switch to {{ $deployModeToggleLabel }}</x-button>
                    </form>
                </div>

                <div class="mt-4 border-t border-slate-100 pt-4">
                    <p class="text-sm font-semibold text-slate-900">Health</p>
                    <ul class="mt-3 space-y-2 text-sm">
                        <li class="flex items-start gap-2">
                            <x-status-dot tone="{{ $backupTone }}" />
                            <span class="text-slate-700">{{ $backupMessage }}</span>
                        </li>
                        <li class="flex items-start gap-2">
                            <x-status-dot tone="{{ $failedDeployTone }}" />
                            <span class="text-slate-700">{{ $failedDeployMessage }}</span>
                        </li>
                        <li class="flex items-start gap-2">
                            <x-status-dot tone="{{ $securityUpdatesTone }}" />
                            <span class="text-slate-700">{{ $securityUpdatesMessage }}</span>
                        </li>
                    </ul>
                    @if ($showHealthMessage)
                        <div class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
                            <p class="font-semibold text-slate-700">Last health check</p>
                            <p class="mt-1">{{ $healthMessage }}</p>
                        </div>
                    @endif
                    @if ($showCurrentError)
                        <div class="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2">
                            <p class="text-xs font-semibold text-red-700">Current issue</p>
                            <p class="mt-1 line-clamp-2 text-xs text-slate-700">{{ $currentErrorMessage }}</p>
                            @if ($showLastErrorLink)
                                <a href="{{ $lastErrorUrl }}"
                                    class="mt-1 inline-block text-xs font-medium text-purple-700 hover:text-purple-900">{{ $lastErrorLabel }}</a>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="mt-4 grid grid-cols-2 gap-2 border-t border-slate-100 pt-4">
                    <a href="{{ route('sites.settings', $site->slug) }}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-purple-50 hover:text-purple-800">
                        <iconify-icon icon="lucide:settings"></iconify-icon>
                        Site settings
                    </a>
                    <a href="{{ route('deployments.index', $site->slug) }}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-purple-50 hover:text-purple-800">
                        <iconify-icon icon="lucide:list"></iconify-icon>
                        Deployments
                    </a>
                </div>
            </x-card>

            <div class="{{ $environmentManagementClass }}">
                <x-card title="Custom domain">
                    <div class="{{ $customDomainExistingClass }}">
                        <code class="block truncate rounded bg-slate-100 px-2 py-1 text-sm text-slate-700">{{ $env->custom_domain }}</code>
                        <div class="mt-3 flex flex-wrap gap-1.5">
                            <x-badge :tone="$dnsTone">DNS {{ ucfirst($env->domain_status) }}</x-badge>
                            <x-badge :tone="$sslTone">SSL {{ ucfirst($env->ssl_status) }}</x-badge>
                        </div>
                        <div class="{{ $customDomainInstructionsClass }}">
                            <p class="text-xs text-slate-600">Add this CNAME at your registrar:</p>
                            <code class="block rounded border border-slate-200 bg-slate-50 p-2 text-[11px] font-mono text-slate-700 break-all">CNAME
                                {{ $env->custom_domain }} -> {{ $customDomainTarget }}</code>
                            <p class="{{ $domainErrorClass }}">{{ $env->domain_check_error }}</p>
                            <form method="POST" action="{{ route('environments.domain.verify', [$site->slug, $env->slug]) }}">
                                @csrf
                                <x-button variant="ghost" size="sm">Verify now</x-button>
                            </form>
                        </div>
                        <form method="POST" action="{{ route('environments.domain.remove', [$site->slug, $env->slug]) }}"
                            class="mt-3 border-t border-slate-100 pt-3" onsubmit="return confirm('Remove custom domain from this branch?')">
                            @csrf @method('DELETE')
                            <button type="submit" class="text-xs font-medium text-red-700 hover:text-red-900">Remove domain</button>
                        </form>
                    </div>
                    <div class="{{ $customDomainEmptyClass }}">
                        <p class="text-sm text-slate-600">Add a per-branch URL for testing or stakeholder review.</p>
                        <form method="POST" action="{{ route('environments.domain', [$site->slug, $env->slug]) }}" class="mt-3 space-y-2">
                            @csrf
                            <input type="text" name="custom_domain" placeholder="staging.example.com" required
                                class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                            <x-button variant="primary" size="sm" class="w-full">Add domain</x-button>
                        </form>
                    </div>
                </x-card>

                <x-card title="Danger zone" tone="danger">
                    <form method="POST" action="{{ route('environments.sanitize', [$site->slug, $env->slug]) }}"
                        onsubmit="return confirm('Sanitize {{ $env->name }}? This scrubs PII from the database. Cannot be undone.')">
                        @csrf
                        <x-button variant="secondary" size="sm" icon="lucide:shield-check" class="w-full">Sanitize database</x-button>
                    </form>
                    <form method="POST" action="{{ route('environments.destroy', [$site->slug, $env->slug]) }}" class="mt-2"
                        onsubmit="return confirm('Delete this environment? This cannot be undone.')">
                        @csrf @method('DELETE')
                        <x-button variant="danger" size="sm" icon="lucide:trash-2" class="w-full">Delete environment</x-button>
                    </form>
                </x-card>
            </div>
        </aside>
    </div>

    @include('components.action-log-modal')
</x-app-layout>
