@props(['env', 'site', 'badge', 'showParent' => false, 'prominent' => false, 'sourceOptions' => null])
@php
    $statusTone = match (true) {
        $env->status === 'active' => 'success',
        in_array($env->status, ['deploying', 'syncing', 'provisioning']) => 'running',
        $env->status === 'failed' => 'danger',
        default => 'neutral',
    };
    $isPulse = in_array($env->status, ['deploying', 'syncing', 'provisioning'], true);
    $rowCls = $prominent
        ? 'p-5 border border-accent-line bg-accent-soft/40 rounded-xl shadow-sm'
        : 'p-4 bg-subtle hover:bg-surface border border-line hover:border-line rounded-xl transition-colors';
    $badgeCls = match ($badge) {
        'PROD' => 'bg-accent-soft text-accent-fg',
        'TEST', 'DEV' => 'bg-info-soft text-info-fg',
        'PREVIEW' => 'bg-warning-soft text-warning-fg',
        default => 'bg-subtle text-fg-muted',
    };
    $isWorkingEnv = in_array($env->status, ['deploying', 'syncing', 'provisioning'], true);
    $deployLabel = match ($env->status) {
        'deploying' => 'Deploying…',
        'syncing' => 'Syncing…',
        'provisioning' => 'Provisioning…',
        default => 'Deploy',
    };
    $parentOptions = collect($sourceOptions ?? [])
        ->reject(fn($sourceEnv) => $sourceEnv->id === $env->id)
        ->values();
    $hasConfiguredProductionDomain =
        $env->isProduction() && ($site->custom_domain || ($site->relationLoaded('domains') ? $site->domains->isNotEmpty() : $site->domains()->exists()));
    $displayUrl = $hasConfiguredProductionDomain ? $site->default_domain_url : $env->url;
    $pendingDeployCount = $env->type !== 'update' && $env->relationLoaded('pendingDeployments') ? $env->pendingDeployments->count() : 0;
@endphp
<div class="relative flex flex-col gap-3 {{ $rowCls }} group">
    {{-- Whole-card link to the environment page --}}
    <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}" class="absolute inset-0 rounded-xl z-0" aria-label="Manage {{ $env->name }}"></a>

    <div class="flex items-start gap-3 min-w-0">
        <x-status-dot :tone="$statusTone" size="lg" :pulse="$isPulse" class="mt-1.5" />
        <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2 flex-wrap">
                <span
                    class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-bold rounded uppercase tracking-wide flex-shrink-0 {{ $badgeCls }}">{{ $badge }}</span>
                <p class="text-sm font-semibold text-fg truncate">{{ $env->name }}</p>
                <x-badge :tone="$statusTone === 'running' ? 'info' : $statusTone">{{ ucfirst($env->status) }}</x-badge>
                @if ($pendingDeployCount > 0)
                    <x-badge tone="purple" icon="lucide:rocket" data-env-deploy-ready>Deploy ready</x-badge>
                @endif
                {{-- Hover cue --}}
                <iconify-icon icon="lucide:chevron-right" class="text-slate-300 group-hover:text-fg-subtle text-sm ml-auto transition-colors"></iconify-icon>
            </div>
            @if ($env->server_path)
                <a href="{{ route('environments.open', [$site->slug, $env->slug]) }}" target="_blank" rel="noopener"
                    class="relative z-10 text-xs text-accent-fg hover:underline inline-flex items-center gap-1 mt-1 truncate max-w-full">
                    <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon> {{ $displayUrl }}
                </a>
            @else
                <p class="text-xs text-fg-muted mt-1 truncate">{{ $displayUrl }} <span class="text-fg-subtle">(not provisioned)</span></p>
            @endif
            <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-fg-muted">
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:git-branch" class="text-xs"></iconify-icon>branch <code
                        class="font-mono text-fg-muted">{{ $env->branch }}</code></span>
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:braces" class="text-xs"></iconify-icon>PHP
                    {{ $site->php_version }}</span>
                @if ($showParent && $env->source)
                    <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:corner-down-right" class="text-xs"></iconify-icon>parent
                        <a href="{{ route('environments.show', [$site->slug, $env->source->slug]) }}"
                            class="relative z-10 text-accent-fg hover:underline">{{ $env->source->name }}</a>
                    </span>
                @endif
                @if ($env->last_deploy_at)
                    <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:rocket" class="text-xs"></iconify-icon>last deploy
                        {{ $env->last_deploy_at->diffForHumans() }}</span>
                @endif
            </div>
            @if (!$env->isProduction() && $parentOptions->isNotEmpty())
                <form method="POST" action="{{ route('environments.parent', [$site->slug, $env->slug]) }}"
                    class="relative z-10 mt-2 inline-flex items-center gap-2 text-xs text-fg-muted">
                    @csrf
                    <label for="parent-{{ $env->slug }}" class="inline-flex items-center gap-1">
                        <iconify-icon icon="lucide:corner-down-right" class="text-xs"></iconify-icon>
                        parent
                    </label>
                    <select id="parent-{{ $env->slug }}" name="source" onchange="this.form.submit()"
                        class="rounded-lg border-line bg-surface py-1 pl-2 pr-7 text-xs font-medium text-fg-muted shadow-sm focus:border-accent focus:ring-accent">
                        @foreach ($parentOptions as $sourceEnv)
                            <option value="{{ $sourceEnv->slug }}" @selected($env->source_environment_id === $sourceEnv->id)>
                                {{ $sourceEnv->name }}
                            </option>
                        @endforeach
                    </select>
                </form>
            @endif
        </div>
    </div>

</div>
