@php
    $overview = app(\App\Services\SiteOverview::class);
    $environments = $site->selectableEnvironments();
@endphp
<x-app-layout title="Environment not found" :currentSite="$site">
    <x-page-header title="Environment not found" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Environments', 'url' => route('sites.environments', $site->slug)],
        ['label' => 'Not found'],
    ]" />
    <x-lifna::card class="max-w-2xl" data-environment-missing>
        <p class="text-fg">{{ $site->name }} has no environment called <code
                class="break-all font-mono text-xs">{{ \Illuminate\Support\Str::limit($missing, 80) }}</code>.</p>
        <p class="mt-1 text-fg-muted">It may have been deleted, or its branch merged. Nothing was opened or changed. Choose an environment to carry on.</p>
        <ul class="mt-4 divide-y divide-line border-y border-line">
            @foreach ($environments as $environment)
                <li><a href="{{ route('environments.show', [$site->slug, $environment->slug]) }}"
                        class="flex min-h-11 items-center justify-between gap-3 py-2 font-medium text-fg hover:underline hover:underline-offset-4">
                        <span class="min-w-0 break-words">{{ $overview->environmentLabel($environment) }}</span>
                        <iconify-icon icon="lucide:chevron-right" class="flex-shrink-0 text-fg-muted" aria-hidden="true"></iconify-icon>
                    </a></li>
            @endforeach
        </ul>
    </x-lifna::card>
</x-app-layout>
