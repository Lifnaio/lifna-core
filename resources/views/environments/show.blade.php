@php
    $activeAction = $env->actions()->whereIn('status', ['pending', 'running'])->latest('id')->first();
    $hasActiveAction = (bool) $activeAction;
    $isWorking = in_array($env->status, ['syncing', 'deploying', 'provisioning'], true) || $hasActiveAction;

    $envDiff = $env->envVarPendingDiff();
    $hasPendingEnv = $env->getPendingEnvVarsDecrypted() !== null;
    $queued = $env->queuedDeployments()->with('triggeredBy')->get();
    $actions = $env->actions()->with(['user', 'environment'])->take(10)->get();

    $statusTone = match (true) {
        $env->status === 'active'                                          => 'success',
        in_array($env->status, ['deploying','syncing','provisioning'])     => 'info',
        $env->status === 'failed'                                          => 'danger',
        default                                                            => 'neutral',
    };

    $lastError = $env->actions()->where('status', 'failed')->latest('id')->first();
    $lastBackup = $env->actions()->where('type', 'backup')->where('status', 'success')->latest('id')->first();
    $failedDeploysIn24h = $env->actions()->where('type', 'deploy')->where('status', 'failed')
        ->where('created_at', '>=', now()->subDay())->count();

    $primaryActionLabel = match (true) {
        $env->status === 'deploying'    => 'Deploying…',
        $env->status === 'syncing'      => 'Syncing…',
        $env->status === 'provisioning' => 'Provisioning…',
        $hasActiveAction && $activeAction->type === 'cron'        => 'Running cron…',
        $hasActiveAction && $activeAction->type === 'cache_clear' => 'Clearing cache…',
        $hasActiveAction && $activeAction->type === 'backup'      => 'Backing up…',
        $hasActiveAction && $activeAction->type === 'restore'     => 'Restoring…',
        $hasActiveAction                                          => 'Working…',
        default                                                   => 'Deploy now',
    };

    $primaryStateLabel = match ($activeAction?->type) {
        'deploy'      => 'Deploying',
        'sync'        => 'Syncing',
        'backup'      => 'Backing up',
        'restore'     => 'Restoring',
        'cron'        => 'Running cron',
        'cache_clear' => 'Clearing cache',
        'sanitize'    => 'Sanitising database',
        'provision'   => 'Provisioning',
        'restart'     => 'Restarting',
        default       => 'Working',
    };
@endphp
<x-app-layout :title="$env->name . ' environment'" :currentSite="$site">
    @if($isWorking)
        <script>window.lifnaAutoRefreshSeconds = 2;</script>
    @endif

    <x-page-header :title="$env->name" icon="lucide:git-branch"
                   :breadcrumbs="[
                        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
                        ['label' => $env->name],
                   ]">
        <x-slot:meta>
            <x-badge :tone="$statusTone" :pulse="$isWorking">{{ ucfirst($env->status) }}</x-badge>
            @if($env->server_path)
                <a href="{{ $env->url }}" target="_blank" class="text-purple-700 hover:underline inline-flex items-center gap-1">
                    {{ $env->url }} <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon>
                </a>
            @else
                <span class="text-slate-500">{{ $env->url }} (not provisioned)</span>
            @endif
            <span>· branch <code class="bg-slate-100 px-1.5 py-0.5 rounded text-xs font-mono">{{ $env->branch }}</code></span>
            @if($env->source)
            <span>· parent
                <a href="{{ route('environments.show', [$site->slug, $env->source->slug]) }}" class="text-purple-700 hover:underline">{{ $env->source->name }}</a>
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

    <div class="grid grid-cols-1 lg:grid-cols-[1fr,320px] gap-6">
        <div class="space-y-5 min-w-0">

            {{-- Live deploy/action status strip --}}
            @if($hasActiveAction)
            @php
                $elapsed = $activeAction->started_at ? abs(now()->diffInSeconds($activeAction->started_at)) : 0;
                $elapsedLabel = $elapsed < 60 ? $elapsed . 's' : intdiv($elapsed, 60) . 'm ' . ($elapsed % 60) . 's';
                $progressPct = max(5, min(100, $activeAction->progress ?? 5));
            @endphp
            <div class="rounded-2xl border border-purple-200 bg-gradient-to-br from-purple-50 to-white shadow-sm p-5"
                 role="status" aria-live="polite">
                <div class="flex items-start justify-between gap-4">
                    <div class="flex items-start gap-3 min-w-0 flex-1">
                        <div class="w-10 h-10 rounded-full bg-purple-100 text-purple-700 flex items-center justify-center flex-shrink-0">
                            <iconify-icon icon="lucide:loader-2" class="text-xl animate-spin"></iconify-icon>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-2 flex-wrap">
                                <p class="text-sm font-semibold text-purple-900 uppercase tracking-wide">{{ $primaryStateLabel }}</p>
                                <x-status-dot tone="running" size="sm" />
                                <span class="text-xs text-slate-500 tabular-nums">elapsed {{ $elapsedLabel }}</span>
                            </div>
                            @if($activeAction->message)
                            <p class="text-sm text-slate-700 mt-1 truncate">
                                <iconify-icon icon="lucide:chevron-right" class="text-slate-400 text-xs"></iconify-icon>
                                <span class="font-mono text-xs">{{ $activeAction->message }}</span>
                            </p>
                            @endif
                        </div>
                    </div>
                    <a href="{{ route('actions.show', [$site->slug, $activeAction->id]) }}"
                       class="inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:text-purple-900 px-2.5 py-1 rounded-md hover:bg-purple-100 focus:outline-none focus:ring-2 focus:ring-purple-500/30 flex-shrink-0">
                        <iconify-icon icon="lucide:file-text" class="text-sm"></iconify-icon>
                        View logs
                    </a>
                </div>
                <div class="mt-3 h-1.5 bg-purple-100 rounded-full overflow-hidden"
                     role="progressbar" aria-valuenow="{{ $progressPct }}" aria-valuemin="0" aria-valuemax="100">
                    <div class="h-full bg-purple-600 transition-all duration-700 ease-out" style="width: {{ $progressPct }}%"></div>
                </div>
                <div class="mt-1 flex items-center justify-between text-[11px] text-slate-500 tabular-nums">
                    <span>{{ $activeAction->type_label }}</span>
                    <span>{{ $progressPct }}%</span>
                </div>
            </div>
            @endif

            {{-- Pending env vars banner --}}
            @if($hasPendingEnv)
            <x-card tone="warning" padding="px-6 pb-5">
                <div class="flex items-start gap-4">
                    <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:settings-2" class="text-amber-700 text-xl"></iconify-icon>
                    </div>
                    <div class="flex-1">
                        <p class="font-semibold text-slate-900">Pending environment variable changes</p>
                        <p class="text-xs text-slate-600 mt-0.5">{{ count($envDiff['added']) }} added · {{ count($envDiff['changed']) }} changed · {{ count($envDiff['removed']) }} removed. Container restarts on apply.</p>
                        @if($envDiff['added'] || $envDiff['changed'] || $envDiff['removed'])
                        <div class="mt-2 flex flex-wrap gap-1">
                            @foreach($envDiff['added'] as $k)<x-badge tone="success">+ {{ $k }}</x-badge>@endforeach
                            @foreach($envDiff['changed'] as $k)<x-badge tone="warning">~ {{ $k }}</x-badge>@endforeach
                            @foreach($envDiff['removed'] as $k)<x-badge tone="danger">- {{ $k }}</x-badge>@endforeach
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
            @if($queued->isNotEmpty())
            <x-card tone="warning" padding="px-6 pb-5">
                <div class="flex items-start gap-4">
                    <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:hourglass" class="text-amber-700 text-xl"></iconify-icon>
                    </div>
                    <div class="flex-1">
                        <p class="font-semibold text-slate-900">{{ $queued->count() }} change{{ $queued->count() === 1 ? '' : 's' }} ready to deploy</p>
                        <ul class="mt-2 space-y-0.5 text-slate-600 text-xs">
                            @foreach($queued->take(5) as $d)
                            <li>
                                <code class="font-mono text-slate-500">{{ substr($d->commit_hash ?? '', 0, 7) ?: 'no hash' }}</code>
                                {{ \Illuminate\Support\Str::limit($d->commit_message ?? $d->branch, 80) }}
                                <span class="text-slate-400">· {{ $d->created_at->diffForHumans() }}</span>
                            </li>
                            @endforeach
                            @if($queued->count() > 5)<li class="text-slate-400">…and {{ $queued->count() - 5 }} more.</li>@endif
                        </ul>
                    </div>
                    <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $env->slug]) }}">
                        @csrf
                        <x-button variant="warning">Deploy {{ $queued->count() === 1 ? 'now' : $queued->count() . ' changes' }}</x-button>
                    </form>
                </div>
            </x-card>
            @endif

            {{-- Action toolbar: secondary + tertiary --}}
            @php
                $envCount = count($env->getEnvVarsDecrypted());
                $tertiaryBtn = 'inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border focus:outline-none focus:ring-2 focus:ring-purple-500/30 transition-colors '
                    . ($hasActiveAction ? 'text-slate-400 border-slate-200 bg-slate-50 cursor-not-allowed' : 'text-slate-700 border-slate-300 bg-white hover:bg-slate-50 shadow-sm');
            @endphp
            <x-action-toolbar>
                <x-slot:secondary>
                    @if($env->server_path)
                    <x-button :href="$env->url" variant="secondary" size="sm" icon="lucide:external-link" target="_blank" rel="noopener">Open site</x-button>
                    @endif
                    <x-button :href="route('deployments.index', $site->slug)" variant="secondary" size="sm" icon="lucide:list">Deployments</x-button>
                </x-slot:secondary>

                <x-slot:tertiary>
                    <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">
                        @csrf
                        <button type="submit" class="{{ $tertiaryBtn }}" @disabled($hasActiveAction)>
                            <iconify-icon icon="lucide:eraser" class="text-base"></iconify-icon> Clear Drupal cache
                        </button>
                    </form>
                    <form method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}">
                        @csrf
                        <button type="submit" class="{{ $tertiaryBtn }}" @disabled($hasActiveAction)>
                            <iconify-icon icon="lucide:clock" class="text-base"></iconify-icon> Run Drupal cron
                        </button>
                    </form>
                    <button type="button"
                            data-feature-modal-url="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Drupal logs — {{ $env->name }}"
                            class="{{ $tertiaryBtn }}">
                        <iconify-icon icon="lucide:list" class="text-base"></iconify-icon> Drupal logs
                    </button>
                    <button type="button"
                            data-feature-modal-url="{{ route('environments.db-console', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Database console — {{ $env->name }}"
                            class="{{ $tertiaryBtn }}">
                        <iconify-icon icon="lucide:database" class="text-base"></iconify-icon>
                        Database console
                        @if($env->isProduction())<span class="ml-0.5 px-1.5 py-0.5 rounded text-[10px] bg-red-100 text-red-700 font-bold">PROD</span>@endif
                    </button>
                    <button type="button"
                            data-shell-open
                            data-start-url="{{ route('environments.shell-start', [$site->slug, $env->slug]) }}"
                            data-env-name="{{ $env->name }}"
                            data-is-prod="{{ $env->isProduction() ? '1' : '0' }}"
                            class="{{ $tertiaryBtn }}">
                        <iconify-icon icon="lucide:terminal" class="text-base"></iconify-icon> Open shell
                    </button>
                    <button type="button"
                            data-feature-modal-url="{{ route('backups.index', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Backups — {{ $env->name }}"
                            class="{{ $tertiaryBtn }}">
                        <iconify-icon icon="lucide:archive" class="text-base"></iconify-icon> Backups
                    </button>
                    <button type="button"
                            data-feature-modal-url="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
                            data-feature-modal-title="Environment variables — {{ $env->name }}"
                            class="{{ $tertiaryBtn }}">
                        <iconify-icon icon="lucide:key-round" class="text-base"></iconify-icon>
                        Environment variables
                        @if($envCount > 0)<span class="ml-0.5 inline-flex items-center justify-center min-w-[18px] px-1 text-[10px] bg-purple-100 text-purple-800 rounded-full font-semibold">{{ $envCount }}</span>@endif
                    </button>
                </x-slot:tertiary>
            </x-action-toolbar>

            @include('environments.partials.shell-modal')
            @include('environments.partials.feature-modal')

            {{-- Sync card --}}
            @if(!$env->isProduction())
            <x-card title="Sync data from another environment"
                    subtitle="Pull code, database or files from another env into this one.">
                @if(session('sync_warning'))
                <div class="p-4 bg-amber-50 border border-amber-200 rounded-xl text-sm text-amber-900 mb-3">
                    <div class="flex items-start gap-2">
                        <iconify-icon icon="lucide:alert-triangle" class="text-amber-700 text-lg flex-shrink-0 mt-0.5"></iconify-icon>
                        <div class="flex-1">{{ session('sync_warning') }}</div>
                    </div>
                    <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" class="mt-3">
                        @csrf
                        <input type="hidden" name="source" value="{{ session('sync_source') }}">
                        <input type="hidden" name="mode" value="{{ session('sync_mode', 'full') }}">
                        <input type="hidden" name="confirmed" value="1">
                        <x-button variant="warning" size="sm">I understand — proceed with sync</x-button>
                    </form>
                </div>
                @else
                <form method="POST" action="{{ route('environments.sync', [$site->slug, $env->slug]) }}" class="space-y-3">
                    @csrf
                    <div class="flex items-start gap-3">
                        <div class="w-10 h-10 rounded-full bg-purple-100 flex items-center justify-center flex-shrink-0">
                            <iconify-icon icon="lucide:arrow-down-up" class="text-purple-700 text-xl"></iconify-icon>
                        </div>
                        <div class="flex-1 grid sm:grid-cols-2 gap-3">
                            <label class="block">
                                <span class="text-xs font-medium text-slate-600">Source environment</span>
                                <select name="source" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                                    @foreach($site->environments->where('slug', '!=', $env->slug) as $otherEnv)
                                    <option value="{{ $otherEnv->slug }}">{{ $otherEnv->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="block">
                                <span class="text-xs font-medium text-slate-600">Sync type</span>
                                <select name="mode" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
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
                        <x-button variant="primary" icon="lucide:arrow-down-up" :disabled="$hasActiveAction">{{ $hasActiveAction ? 'Working…' : 'Sync environment' }}</x-button>
                    </div>
                </form>
                @endif
            </x-card>
            @endif

            <x-activity-feed :actions="$actions"
                             :viewAllUrl="route('deployments.index', $site->slug)" />
        </div>

        {{-- Right context sidebar --}}
        <aside class="space-y-5">
            <x-card title="Status">
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between"><dt class="text-slate-500">State</dt><dd><x-badge :tone="$statusTone" :pulse="$isWorking">{{ ucfirst($env->status) }}</x-badge></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Branch</dt><dd class="font-mono text-xs text-slate-700">{{ $env->branch }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Type</dt><dd class="text-slate-700">{{ ucfirst($env->type) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Last deploy</dt><dd class="text-slate-700">{{ $env->last_deploy_at ? $env->last_deploy_at->diffForHumans() : '—' }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Database</dt><dd class="text-slate-700">{{ $site->usesMariadb() ? 'MariaDB' : 'SQLite' }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Last backup</dt>
                        <dd class="text-slate-700">{{ $lastBackup ? $lastBackup->created_at->diffForHumans() : '—' }}</dd>
                    </div>
                    @if($lastError)
                    <div class="pt-2 mt-2 border-t border-slate-100">
                        <dt class="text-xs text-red-600 font-semibold flex items-center gap-1">
                            <iconify-icon icon="lucide:alert-triangle" class="text-sm"></iconify-icon> Last error
                        </dt>
                        <dd class="text-xs text-slate-600 mt-1 line-clamp-2">{{ $lastError->message ?: $lastError->activity_title }}</dd>
                        <a href="{{ route('actions.show', [$site->slug, $lastError->id]) }}" class="text-xs text-purple-700 hover:text-purple-900 mt-1 inline-block">View error log →</a>
                    </div>
                    @endif
                </dl>
            </x-card>

            {{-- Health / confidence signals --}}
            <x-card title="Health">
                <ul class="space-y-2 text-sm">
                    <li class="flex items-start gap-2">
                        @if($lastBackup && $lastBackup->created_at->gt(now()->subDay()))
                            <x-status-dot tone="success" /><span class="text-slate-700">Daily backups active</span>
                        @else
                            <x-status-dot tone="warning" /><span class="text-slate-700">No recent backup ({{ $lastBackup ? 'last ' . $lastBackup->created_at->diffForHumans() : 'never' }})</span>
                        @endif
                    </li>
                    <li class="flex items-start gap-2">
                        @if($failedDeploysIn24h === 0)
                            <x-status-dot tone="success" /><span class="text-slate-700">No failed deploys in 24h</span>
                        @else
                            <x-status-dot tone="danger" /><span class="text-slate-700">{{ $failedDeploysIn24h }} failed deploy{{ $failedDeploysIn24h === 1 ? '' : 's' }} in 24h</span>
                        @endif
                    </li>
                    <li class="flex items-start gap-2">
                        @if($site->auto_security_updates ?? true)
                            <x-status-dot tone="success" /><span class="text-slate-700">Auto security updates enabled</span>
                        @else
                            <x-status-dot tone="warning" /><span class="text-slate-700">Auto security updates disabled</span>
                        @endif
                    </li>
                </ul>
            </x-card>

            <x-card title="Deploy mode">
                <p class="text-sm text-slate-600">
                    @if($env->isManualDeploy())
                        <span class="font-semibold text-slate-900">Manual.</span> Pushes to <code class="bg-slate-100 px-1 rounded">{{ $env->branch }}</code> queue here.
                    @else
                        <span class="font-semibold text-slate-900">Automatic.</span> Every push to <code class="bg-slate-100 px-1 rounded">{{ $env->branch }}</code> deploys.
                    @endif
                </p>
                <form method="POST" action="{{ route('deployments.deploy-mode', [$site->slug, $env->slug]) }}" class="mt-3">
                    @csrf
                    <input type="hidden" name="deploy_mode" value="{{ $env->isManualDeploy() ? 'auto' : 'manual' }}">
                    <x-button variant="ghost" size="sm">Switch to {{ $env->isManualDeploy() ? 'automatic' : 'manual' }}</x-button>
                </form>
            </x-card>

            @if(!$env->isProduction())
            <x-card title="Custom domain">
                @if($env->custom_domain)
                <div class="flex items-center gap-2 mb-3 flex-wrap">
                    <code class="text-sm bg-slate-100 px-2 py-1 rounded">{{ $env->custom_domain }}</code>
                </div>
                @php
                    $dnsTone = ['none' => 'neutral', 'pending' => 'warning', 'verified' => 'success', 'failed' => 'danger'][$env->domain_status] ?? 'neutral';
                    $sslTone = ['none' => 'neutral', 'pending' => 'warning', 'active' => 'success', 'failed' => 'danger'][$env->ssl_status] ?? 'neutral';
                @endphp
                <div class="flex gap-1.5 flex-wrap mb-3">
                    <x-badge :tone="$dnsTone">DNS: {{ ucfirst($env->domain_status) }}</x-badge>
                    <x-badge :tone="$sslTone">SSL: {{ ucfirst($env->ssl_status) }}</x-badge>
                </div>
                @if($env->domain_status !== 'verified')
                <p class="text-xs text-slate-600 mb-1">Add at your registrar:</p>
                <code class="block bg-slate-50 border border-slate-200 p-2 rounded text-[11px] font-mono break-all">CNAME {{ $env->custom_domain }} → {{ parse_url($env->url, PHP_URL_HOST) }}</code>
                @if($env->domain_check_error)<p class="text-xs text-red-600 mt-1">{{ $env->domain_check_error }}</p>@endif
                <form method="POST" action="{{ route('environments.domain.verify', [$site->slug, $env->slug]) }}" class="mt-2">
                    @csrf
                    <x-button variant="ghost" size="sm">Verify now</x-button>
                </form>
                @endif
                <form method="POST" action="{{ route('environments.domain.remove', [$site->slug, $env->slug]) }}" class="mt-3 pt-3 border-t border-slate-100"
                      onsubmit="return confirm('Remove custom domain from this branch?')">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-xs text-red-700 hover:text-red-900 font-medium">Remove domain</button>
                </form>
                @else
                <p class="text-xs text-slate-500 mb-2">Add a per-branch URL like <code class="bg-slate-100 px-1 rounded">staging.example.com</code>.</p>
                <form method="POST" action="{{ route('environments.domain', [$site->slug, $env->slug]) }}" class="space-y-2">
                    @csrf
                    <input type="text" name="custom_domain" placeholder="staging.example.com" required
                           class="w-full rounded-lg border-slate-300 shadow-sm focus:border-purple-700 focus:ring-purple-700 text-sm">
                    <x-button variant="primary" size="sm" class="w-full">Add domain</x-button>
                </form>
                @endif
            </x-card>
            @endif

            @if(!$env->isProduction())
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
            @endif
        </aside>
    </div>

    @include('components.action-log-modal')
</x-app-layout>
