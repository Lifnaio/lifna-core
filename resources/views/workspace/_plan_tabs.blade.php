@php
    $tabs = [
        'overview' => ['Overview', route('workspace.overview')],
        'subscription' => ['Subscription', route('workspace.subscription')],
        'infrastructure' => ['Infrastructure', route('workspace.infrastructure')],
        'invoices' => ['Invoices and payment', route('workspace.billing')],
        'usage' => ['Usage', route('workspace.usage')],
    ];
@endphp
<x-lifna::page-header title="Usage and billing" :subtitle="'What ' . $workspaceName . ' pays Lifna, what it pays other providers, and what it uses.'" />
<x-lifna::tabs label="Usage and billing sections" :select="true">
    @foreach ($tabs as $key => [$label, $href])
        <x-lifna::tab :href="$href" :active="$current === $key">{{ $label }}</x-lifna::tab>
    @endforeach
</x-lifna::tabs>
