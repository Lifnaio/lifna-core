{{-- The sections of one environment. Deployment history is a page of its own, so it shows them too and is never a dead end. --}}
@php
    $workspaceTabs = ['overview' => 'Overview', 'deployments' => 'Deployments', 'console' => 'Console', 'data' => 'Data', 'settings' => 'Settings'];
    if (Gate::denies('update', $site)) {
        unset($workspaceTabs['console'], $workspaceTabs['data']);
    }
@endphp
<x-lifna::tabs label="{{ $env->label() }} sections" class="mb-6" data-environment-tabs>
    @foreach ($workspaceTabs as $tabKey => $tabLabel)
        @if ($tabKey === 'deployments')
            <x-lifna::tab :href="route('deployments.index', [$site->slug, 'env' => $env->slug])" :active="$current === $tabKey" :count="$waiting ?: null"
                countLabel="{{ $waiting }} waiting for release">{{ $tabLabel }}</x-lifna::tab>
        @else
            <x-lifna::tab :href="route('environments.show', array_filter([$site->slug, $env->slug, 'tab' => $tabKey === 'overview' ? null : $tabKey]))" :active="$current === $tabKey" data-environment-tab="{{ $tabKey }}">{{ $tabLabel }}</x-lifna::tab>
        @endif
    @endforeach
</x-lifna::tabs>
