<x-app-layout title="Add a server">
    <x-page-header title="Add a server"
        subtitle="A server for your sites. Lifna can create one at a provider, or you can connect one you already have. Several sites can share it."
        :breadcrumbs="[['label' => 'Your servers', 'url' => route('servers.index')], ['label' => 'Add a server']]" />

    @include('servers._order_form', [
        'mode' => 'customer',
        'action' => route('servers.store'),
        'cancelUrl' => $returnToSite ? route('sites.create') : route('servers.index'),
        'selectedProvider' => request()->query('provider'),
        'podsEnabled' => true,
        'allowConnect' => true,
        'returnToSite' => $returnToSite,
    ])
</x-app-layout>
