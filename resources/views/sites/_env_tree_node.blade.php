@props([
    'env',
    'site',
    'childrenByParentId',
    'depth' => 0,
    'visited' => [],
    'isLast' => true,
    'inactiveBranches' => null,
    'canAddEnv' => false,
    'devEnv' => null,
    'sourceOptions' => null,
])
@php
    $badge = match (true) {
        $env->isProduction() => 'PROD',
        $env->isDevelopment() => 'TEST',
        $env->isPreview() => 'PREVIEW',
        default => strtoupper($env->type),
    };
    $nextVisited = array_merge($visited, [$env->id]);
    $children = ($childrenByParentId->get($env->id) ?? collect())
        ->reject(fn($child) => in_array($child->id, $nextVisited, true))
        ->sortBy(fn($child) => sprintf('%02d-%s', ['development' => 0, 'preview' => 1][$child->type] ?? 9, $child->name))
        ->values();
    $inactiveBranchChildren = $env->isProduction() ? collect($inactiveBranches ?? [])->values() : collect();
@endphp

<div class="relative {{ $depth > 0 ? 'pl-7' : '' }}">
    @if ($depth > 0)
        <span class="absolute left-0 top-0 w-px bg-slate-200 {{ $isLast ? 'h-7' : 'bottom-0' }}"></span>
        <span class="absolute left-0 top-7 h-px w-5 bg-slate-200"></span>
    @endif

    @include('sites._env_row', [
        'env' => $env,
        'site' => $site,
        'badge' => $badge,
        'showParent' => false,
        'prominent' => $depth === 0,
        'sourceOptions' => $sourceOptions,
    ])

    @if ($children->isNotEmpty() || $inactiveBranchChildren->isNotEmpty())
        <div class="mt-3 space-y-3">
            @foreach ($children as $child)
                @include('sites._env_tree_node', [
                    'env' => $child,
                    'site' => $site,
                    'childrenByParentId' => $childrenByParentId,
                    'depth' => $depth + 1,
                    'visited' => $nextVisited,
                    'isLast' => $inactiveBranchChildren->isEmpty() && $loop->last,
                    'inactiveBranches' => $inactiveBranches,
                    'canAddEnv' => $canAddEnv,
                    'devEnv' => $devEnv,
                    'sourceOptions' => $sourceOptions,
                ])
            @endforeach

            @foreach ($inactiveBranchChildren as $branch)
                @include('sites._inactive_branch_tree_node', [
                    'branch' => $branch,
                    'site' => $site,
                    'depth' => $depth + 1,
                    'isLast' => $loop->last,
                    'canAddEnv' => $canAddEnv,
                    'devEnv' => $devEnv,
                    'sourceOptions' => $sourceOptions,
                ])
            @endforeach
        </div>
    @endif
</div>
