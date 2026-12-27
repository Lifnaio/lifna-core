<x-app-layout title="Older per-site plans (Admin)">
    <x-lifna::page-header title="Billing" subtitle="Customers still on the per-site plan. They stay on it until each one agrees to move." />
    @include('admin.partials.tabs', ['group' => 'billing'])
    @if ($customers->isEmpty())
        <x-lifna::empty-state icon="lucide:check" title="Nobody is on the older plan" description="Every site is on a workspace plan or a server." />
    @else
        <x-lifna::table caption="Customers on the per-site plan">
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">Customer</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Sites</th>
                    <th scope="col" class="px-4 py-2.5"><span class="sr-only">Preview</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($customers as $customer)
                    <tr>
                        <td data-primary class="px-4 py-3"><span class="font-medium text-fg">{{ $customer->name }}</span><span
                                class="block text-xs text-fg-muted">{{ $customer->email }}</span></td>
                        <td data-label="Sites" class="px-4 py-3 text-fg-muted">{{ $customer->sites->pluck('name')->join(', ') }}</td>
                        <td class="px-4 py-3 sm:text-right"><x-lifna::link :href="route('admin.older-plans.show', $customer)">Preview the move<span class="sr-only"> of
                                    {{ $customer->name }}</span></x-lifna::link></td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
    @endif
</x-app-layout>
