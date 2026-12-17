<x-app-layout title="Add a Pod (Admin)">
    <x-page-header title="Add a Pod"
        subtitle="Grow the shared pool that hosts customers' sites. Each new environment goes to a Pod whose role is made for its type first, then the one with the fewest environments, then the one using the least memory."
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
