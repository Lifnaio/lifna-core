@php
    $activeAction = $site
        ->actions()
        ->whereIn('status', ['pending', 'running'])
        ->latest('id')
        ->first();
    $hasActiveAction = (bool) $activeAction;
    $envs = $site->environments->load('pendingDeployments');
    $prodEnv = $envs->firstWhere('type', 'production');
    $devEnv = $envs->firstWhere('type', 'development');
    $previews = $envs->where('type', 'preview')->sortBy('name')->values();
    $pilotUpdateEnvs = $envs->where('type', 'update')->sortBy('name')->values();
    $activeBranches = $envs->pluck('branch')->filter()->unique()->values();
    $inactiveBranches = collect($branches ?? [])
        ->filter()
        ->unique()
        ->reject(fn($branch) => $activeBranches->contains($branch))
        ->values();
    $previewMax = (int) config('lifna.max_preview_environments');
@endphp

<x-app-layout :title="$site->name . ' environments'" :currentSite="$site">
    <x-page-header title="Environments" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Environments'],
    ]">
        <x-slot:meta>
            <span>The live site, and the test and preview copies that branch from it.</span>
        </x-slot:meta>
    </x-page-header>

    <div data-live-action-slot @class(['mb-5' => $hasActiveAction])>
        @if ($hasActiveAction)
            <x-live-action-strip :action="$activeAction" :site="$site" />
        @endif
    </div>

    <div class="space-y-5">
        @include('sites.partials.environment-tree')
    </div>

    @include('sites.partials.deploy-script')
</x-app-layout>
