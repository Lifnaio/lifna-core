<x-app-layout title="Add a Pod (Admin)">
    <x-page-header title="Add a Pod" subtitle="Grow the shared pool that hosts customers' sites. New sites go to whichever shared Pod has the most room."
        icon="lucide:server" :breadcrumbs="[['label' => 'Servers', 'url' => route('admin.servers')], ['label' => 'Add a Pod']]" />

    @if (!$podsEnabled)
        <x-alert tone="warning" title="Pods are turned off" class="mb-4">
            Set <code class="font-mono">LIFNA_POD_ENABLED=true</code> to add Pods.
        </x-alert>
    @endif

    @include('admin.servers._setup_problems')

    @include('servers._order_form', [
        'mode' => 'admin',
        'action' => route('admin.servers.store'),
        'cancelUrl' => route('admin.servers'),
        'selectedProvider' => request()->query('provider'),
    ])
</x-app-layout>
