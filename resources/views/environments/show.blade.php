@php
    $hasActiveAction = $env->actions()->whereIn('status', ['pending', 'running'])->exists();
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
                <x-button variant="primary" icon="lucide:rocket">Deploy now</x-button>
            </form>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 lg:grid-cols-[1fr,320px] gap-6">
        <div class="space-y-5 min-w-0">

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

            {{-- Secondary action row --}}
            <div class="flex flex-wrap items-center gap-2">
                <form method="POST" action="{{ route('environments.clear-cache', [$site->slug, $env->slug]) }}">@csrf<x-button variant="secondary" size="sm" icon="lucide:eraser">Clear cache</x-button></form>
                <form method="POST" action="{{ route('environments.run-cron', [$site->slug, $env->slug]) }}">@csrf<x-button variant="secondary" size="sm" icon="lucide:clock">Run cron</x-button></form>
                <button type="button"
                        data-feature-modal-url="{{ route('environments.drupal-logs', [$site->slug, $env->slug]) }}"
                        data-feature-modal-title="Drupal logs — {{ $env->name }}"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-700 border border-slate-300 hover:bg-slate-50 rounded-lg shadow-sm">
                    <iconify-icon icon="lucide:file-text" class="text-base"></iconify-icon> View logs
                </button>
                <button type="button"
                        data-feature-modal-url="{{ route('environments.db-console', [$site->slug, $env->slug]) }}"
                        data-feature-modal-title="Database console — {{ $env->name }}"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-700 border border-slate-300 hover:bg-slate-50 rounded-lg shadow-sm">
                    <iconify-icon icon="lucide:database" class="text-base"></iconify-icon> Database console
                    @if($env->isProduction())<span class="ml-0.5 text-[10px] text-red-600 font-bold">PROD</span>@endif
                </button>
                <button type="button"
                        data-shell-open
                        data-start-url="{{ route('environments.shell-start', [$site->slug, $env->slug]) }}"
                        data-env-name="{{ $env->name }}"
                        data-is-prod="{{ $env->isProduction() ? '1' : '0' }}"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-700 border border-slate-300 hover:bg-slate-50 rounded-lg shadow-sm">
                    <iconify-icon icon="lucide:terminal" class="text-base"></iconify-icon> Open shell
                </button>
                <button type="button"
                        data-feature-modal-url="{{ route('backups.index', [$site->slug, $env->slug]) }}"
                        data-feature-modal-title="Backups — {{ $env->name }}"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-700 border border-slate-300 hover:bg-slate-50 rounded-lg shadow-sm">
                    <iconify-icon icon="lucide:archive" class="text-base"></iconify-icon> Backups
                </button>
                <button type="button"
                        data-feature-modal-url="{{ route('environments.env-vars', [$site->slug, $env->slug]) }}"
                        data-feature-modal-title="Environment variables — {{ $env->name }}"
                        class="inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-700 border border-slate-300 hover:bg-slate-50 rounded-lg shadow-sm">
                    <iconify-icon icon="lucide:key-round" class="text-base"></iconify-icon>
                    Env vars
                    @php $envCount = count($env->getEnvVarsDecrypted()); @endphp
                    @if($envCount > 0)<span class="ml-0.5 inline-flex items-center justify-center px-1.5 text-[10px] bg-purple-100 text-purple-800 rounded-full font-semibold">{{ $envCount }}</span>@endif
                </button>
            </div>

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
                        <x-button variant="primary" icon="lucide:arrow-down-up">Sync environment</x-button>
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
                    <div class="flex justify-between"><dt class="text-slate-500">State</dt><dd><x-badge :tone="$statusTone">{{ ucfirst($env->status) }}</x-badge></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Branch</dt><dd class="font-mono text-xs text-slate-700">{{ $env->branch }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Type</dt><dd class="text-slate-700">{{ ucfirst($env->type) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Last deploy</dt><dd class="text-slate-700">{{ $env->last_deploy_at ? $env->last_deploy_at->diffForHumans() : '—' }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Database</dt><dd class="text-slate-700">{{ $site->usesMariadb() ? 'MariaDB' : 'SQLite' }}</dd></div>
                </dl>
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
