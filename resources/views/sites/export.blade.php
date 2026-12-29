@php
    $environmentName = $selectedEnvironment ? app(\App\Services\SiteOverview::class)->environmentLabel($selectedEnvironment) : null;
    $newToken = session('local_access_token');
    // "download" is what the export tab was called, and pages still link to it.
    $activeTab = match (true) {
        in_array(request('tab'), ['export', 'download'], true) || $errors->hasAny(['type', 'gdpr_acknowledged']) => 'export',
        request('tab') === 'import' => 'import',
        default => 'ddev',
    };
    $tabLink = fn(string $tab) => route('exports.create', array_filter([$site->slug, 'tab' => $tab, 'env' => $selectedEnvironment?->slug]));
@endphp

<x-app-layout title="Data and local development" :currentSite="$site">
    <x-lifna::page-header title="Data and local development" subtitle="Work on this site on your own computer, bring data in, or download a copy."
        :breadcrumbs="[
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Data and local development'],
        ]" />

    <x-lifna::tabs label="Data and local development sections" class="mb-6">
        <x-lifna::tab :href="$tabLink('ddev')" :active="$activeTab === 'ddev'" icon="lucide:laptop">DDEV</x-lifna::tab>
        <x-lifna::tab :href="$tabLink('import')" :active="$activeTab === 'import'" icon="lucide:upload">Import</x-lifna::tab>
        <x-lifna::tab :href="$tabLink('export')" :active="$activeTab === 'export'" icon="lucide:download">Export</x-lifna::tab>
    </x-lifna::tabs>

    @if ($selectedEnvironment)
        <x-partials.environment-picker :environments="$environments" :env="$selectedEnvironment" :keep="['tab' => $activeTab]" />
    @endif

    @if (!$selectedEnvironment)
        <x-lifna::empty-state icon="lucide:git-branch" title="No environments yet"
            description="This opens once the site’s first environment has been created." />
    @elseif ($activeTab === 'export')
        @include('sites.data.export')
    @else
        @include('sites.data.' . $activeTab)
    @endif
</x-app-layout>
