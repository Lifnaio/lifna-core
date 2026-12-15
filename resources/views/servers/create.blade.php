<x-app-layout title="Add a server">
    <x-page-header title="Add a server"
        subtitle="A server that runs only your sites. Pick where it runs and how big it is, and Lifna sets it up and looks after it." icon="lucide:server"
        :breadcrumbs="[['label' => 'Your servers', 'url' => route('servers.index')], ['label' => 'Add a server']]" />

    @include('servers._order_form', [
        'mode' => 'customer',
        'action' => route('servers.store'),
        'cancelUrl' => $returnToSite ? route('sites.create') : route('servers.index'),
        'selectedProvider' => request()->query('provider'),
        'podsEnabled' => true,
    ])
</x-app-layout>
