@php
    $groups = [
        'accounts' => [
            ['Accounts', route('admin.users'), 'admin.users*'],
            ['Teams', route('admin.teams'), 'admin.teams'],
            ['Agencies', route('admin.agencies'), 'admin.agencies'],
            ['Interest', route('admin.interest'), 'admin.interest*'],
        ],
        'billing' => [
            ['Workspaces', route('admin.workspaces'), 'admin.workspaces*'],
            ['Older per-site plans', route('admin.older-plans'), 'admin.older-plans*'],
            ['Server revenue', route('admin.revenue'), 'admin.revenue*'],
            ['Billing deals', route('admin.billing-deals'), 'admin.billing-deals*'],
            ['Discount applications', route('admin.discount-applications'), 'admin.discount-applications*'],
        ],
    ];
@endphp
<x-lifna::tabs :label="$group === 'accounts' ? 'Account sections' : 'Billing sections'" :select="true" class="mb-6" data-admin-tabs="{{ $group }}">
    @foreach ($groups[$group] as [$label, $href, $match])
        <x-lifna::tab :href="$href" :active="request()->routeIs($match)">{{ $label }}</x-lifna::tab>
    @endforeach
</x-lifna::tabs>
<h2 class="sr-only">{{ collect($groups[$group])->first(fn($tab) => request()->routeIs($tab[2]))[0] ?? '' }}</h2>
