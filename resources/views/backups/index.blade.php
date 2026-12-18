@if (request()->boolean('modal'))
    @include('backups._content', compact('site', 'env', 'backups'))
@else
    <x-app-layout :title="$env->name . ' — Backups'" :currentSite="$site">
        <div class="max-w-4xl mx-auto space-y-6">
            <x-page-header title="Backups — {{ $env->name }}" icon="lucide:archive" :breadcrumbs="[
                ['label' => 'Sites', 'url' => route('sites.index')],
                ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
                ['label' => $env->name, 'url' => route('environments.show', [$site->slug, $env->slug])],
                ['label' => 'Backups'],
            ]" />

            @include('environments.partials.tabs', ['current' => 'backups'])

            @include('backups._content', compact('site', 'env', 'backups'))
        </div>
    </x-app-layout>
@endif
