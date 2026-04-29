@props(['env', 'site', 'badge', 'showParent' => false, 'prominent' => false])
@php
    $statusTone = match (true) {
        $env->status === 'active'                                       => 'success',
        in_array($env->status, ['deploying','syncing','provisioning'])  => 'running',
        $env->status === 'failed'                                       => 'danger',
        default                                                         => 'neutral',
    };
    $isPulse = in_array($env->status, ['deploying','syncing','provisioning'], true);
    $rowCls = $prominent
        ? 'p-5 border border-purple-200 bg-gradient-to-br from-purple-50/50 to-white rounded-xl shadow-sm'
        : 'p-4 bg-slate-50 hover:bg-white border border-slate-100 hover:border-slate-200 rounded-xl transition-colors';
    $badgeCls = match ($badge) {
        'PROD'        => 'bg-purple-100 text-purple-800',
        'TEST', 'DEV' => 'bg-blue-100 text-blue-800',
        'PREVIEW'     => 'bg-amber-100 text-amber-800',
        default       => 'bg-slate-100 text-slate-700',
    };
    $isWorkingEnv = in_array($env->status, ['deploying','syncing','provisioning'], true);
    $deployLabel = match ($env->status) {
        'deploying'    => 'Deploying…',
        'syncing'      => 'Syncing…',
        'provisioning' => 'Provisioning…',
        default        => 'Deploy',
    };
@endphp
<div class="flex flex-col gap-3 {{ $rowCls }}">
    <div class="flex items-start gap-3 min-w-0">
        <x-status-dot :tone="$statusTone" size="lg" :pulse="$isPulse" class="mt-1.5" />
        <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2 flex-wrap">
                <span class="inline-flex items-center px-1.5 py-0.5 text-[10px] font-bold rounded uppercase tracking-wide flex-shrink-0 {{ $badgeCls }}">{{ $badge }}</span>
                <p class="text-sm font-semibold text-slate-900 truncate">{{ $env->name }}</p>
                <x-badge :tone="$statusTone === 'running' ? 'info' : $statusTone">{{ ucfirst($env->status) }}</x-badge>
            </div>
            @if($env->server_path)
            <a href="{{ $env->url }}" target="_blank" rel="noopener" class="text-xs text-purple-700 hover:underline inline-flex items-center gap-1 mt-1 truncate max-w-full">
                <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon> {{ $env->url }}
            </a>
            @else
            <p class="text-xs text-slate-500 mt-1 truncate">{{ $env->url }} <span class="text-slate-400">(not provisioned)</span></p>
            @endif
            <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-slate-500">
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:git-branch" class="text-xs"></iconify-icon>branch <code class="font-mono text-slate-700">{{ $env->branch }}</code></span>
                @if($showParent && $env->source)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:corner-down-right" class="text-xs"></iconify-icon>parent
                    <a href="{{ route('environments.show', [$site->slug, $env->source->slug]) }}" class="text-purple-700 hover:underline">{{ $env->source->name }}</a>
                </span>
                @endif
                @if($env->last_deploy_at)
                <span class="inline-flex items-center gap-1"><iconify-icon icon="lucide:rocket" class="text-xs"></iconify-icon>last deploy {{ $env->last_deploy_at->diffForHumans() }}</span>
                @endif
            </div>
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-1.5">
        <a href="{{ route('environments.show', [$site->slug, $env->slug]) }}"
           class="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-semibold text-purple-700 bg-purple-50 hover:bg-purple-100 rounded-md focus:outline-none focus:ring-2 focus:ring-purple-500/30">
            <iconify-icon icon="lucide:settings-2" class="text-xs"></iconify-icon> Manage
        </a>
        @if($env->server_path)
        <a href="{{ $env->url }}" target="_blank" rel="noopener"
           class="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-md focus:outline-none focus:ring-2 focus:ring-purple-500/30">
            <iconify-icon icon="lucide:external-link" class="text-xs"></iconify-icon> Open
        </a>
        @endif
        <form method="POST" action="{{ route('deployments.deploy', [$site->slug, $env->slug]) }}" class="inline">
            @csrf
            <button type="submit" @disabled($isWorkingEnv)
                    class="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-md focus:outline-none focus:ring-2 focus:ring-purple-500/30 disabled:opacity-50 disabled:cursor-not-allowed">
                <iconify-icon icon="{{ $isWorkingEnv ? 'lucide:loader-2' : 'lucide:rocket' }}" class="text-xs {{ $isWorkingEnv ? 'animate-spin' : '' }}"></iconify-icon>
                {{ $deployLabel }}
            </button>
        </form>
        @if(! $env->isProduction() && $site->productionEnvironment)
        <button type="button" onclick="openConfirmModal('confirm-promote-{{ $env->slug }}')"
                class="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium text-purple-700 hover:bg-purple-50 rounded-md focus:outline-none focus:ring-2 focus:ring-purple-500/30">
            <iconify-icon icon="lucide:arrow-up-circle" class="text-xs"></iconify-icon> Promote to production
        </button>
        @endif
    </div>
</div>

@if(! $env->isProduction() && $site->productionEnvironment)
<x-confirm-modal id="confirm-promote-{{ $env->slug }}"
                 title="Promote {{ $env->name }} to production?"
                 message="This will merge {{ $env->branch }} into {{ $site->productionEnvironment->branch }} and deploy to production."
                 confirmLabel="Yes, promote"
                 confirmTone="primary"
                 :action="route('environments.promote', [$site->slug, $env->slug])">
    <x-slot:extra>
        <div class="rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs text-amber-900">
            <p class="flex items-start gap-1.5"><iconify-icon icon="lucide:alert-triangle" class="text-amber-700 mt-0.5"></iconify-icon><span>This overwrites production code and configuration. Only promote when {{ $env->name }} is verified.</span></p>
        </div>
        <dl class="text-xs text-slate-600 mt-3 space-y-1">
            <div class="flex justify-between"><dt>Source</dt><dd class="font-mono text-slate-900">{{ $env->name }} ({{ $env->branch }})</dd></div>
            <div class="flex justify-between"><dt>Target</dt><dd class="font-mono text-slate-900">{{ $site->productionEnvironment->name }} ({{ $site->productionEnvironment->branch }})</dd></div>
        </dl>
    </x-slot:extra>
</x-confirm-modal>
@endif
