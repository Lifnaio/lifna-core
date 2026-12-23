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
        <span class="absolute left-0 top-0 w-px bg-subtle-active {{ $isLast ? 'h-7' : 'bottom-0' }}"></span>
        <span class="absolute left-0 top-7 h-px w-5 bg-subtle-active"></span>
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

            @if ($inactiveBranchChildren->isNotEmpty())
                <div class="relative pl-7">
                    <span class="absolute left-0 top-0 h-7 w-px bg-subtle-active"></span>
                    <span class="absolute left-0 top-7 h-px w-5 bg-subtle-active"></span>
                    <details data-inactive-branches class="group/inactive rounded-card border border-dashed border-line-control bg-subtle">
                        <summary
                            class="flex cursor-pointer list-none items-center gap-2 rounded-card px-4 py-3 text-sm text-fg-muted hover:bg-surface focus:outline-none focus-visible:ring-2 focus-visible:ring-accent/30 [&::-webkit-details-marker]:hidden">
                            <iconify-icon icon="lucide:chevron-right" class="text-fg-subtle transition-transform group-open/inactive:rotate-90"></iconify-icon>
                            <iconify-icon icon="lucide:git-branch" class="text-fg-subtle"></iconify-icon>
                            <span class="font-medium text-fg-muted">{{ $inactiveBranchChildren->count() }} unprovisioned
                                {{ \Illuminate\Support\Str::plural('branch', $inactiveBranchChildren->count()) }}</span>
                            <span class="text-xs text-fg-muted">on GitHub, not running as environments</span>
                        </summary>
                        <div class="space-y-3 px-3 pb-3">
                            @foreach ($inactiveBranchChildren as $branch)
                                @include('sites._inactive_branch_tree_node', [
                                    'branch' => $branch,
                                    'site' => $site,
                                    'depth' => 0,
                                    'isLast' => $loop->last,
                                    'canAddEnv' => $canAddEnv,
                                    'devEnv' => $devEnv,
                                    'sourceOptions' => $sourceOptions,
                                ])
                            @endforeach
                        </div>
                    </details>
                </div>
            @endif
        </div>
    @endif
</div>
