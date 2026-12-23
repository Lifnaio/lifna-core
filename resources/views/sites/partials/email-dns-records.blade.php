{{-- DNS records to copy into the domain's DNS settings. Below 640px each record becomes a labelled block. --}}
@php $framed ??= true; @endphp
<x-lifna::table :caption="$caption" @class([
    'mt-3' => $framed,
    '!rounded-none !border-0 !shadow-none' => !$framed,
])>
    <thead class="border-b border-line text-left text-xs text-fg-muted">
        <tr>
            @foreach (['Type', 'Name', 'Value', 'Priority', 'Status'] as $column)
                <th scope="col" class="px-4 py-2.5 font-medium">{{ $column }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody class="divide-y divide-line">
        @foreach ($records as $record)
            <tr class="align-top">
                <td data-primary class="px-4 py-3 font-mono text-xs leading-6 text-fg">{{ $record['type'] ?? 'TXT' }}</td>
                @foreach (['Name' => $record['name'] ?? '@', 'Value' => $record['value'] ?? ''] as $label => $value)
                    <td data-label="{{ $label }}" class="px-4 py-3">
                        <span class="flex items-start gap-1">
                            <code class="min-w-0 break-all font-mono text-xs leading-6 text-fg">{{ $value }}</code>
                            <button type="button" data-copy-value="{{ $value }}"
                                class="inline-flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-control text-fg-muted hover:bg-subtle hover:text-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent"
                                aria-label="Copy {{ strtolower($label) }}">
                                <iconify-icon icon="lucide:copy" aria-hidden="true"></iconify-icon>
                            </button>
                        </span>
                    </td>
                @endforeach
                <td data-label="Priority" class="px-4 py-3 font-mono text-xs leading-6 text-fg-muted">{{ $record['priority'] ?? 'None' }}</td>
                <td data-label="Status" class="px-4 py-3"><x-lifna::badge
                        :tone="\App\Models\SiteSendingDomain::toneFor($record['status'] ?? null)">{{ \App\Models\SiteSendingDomain::labelFor($record['status'] ?? null) }}</x-lifna::badge></td>
            </tr>
        @endforeach
    </tbody>
</x-lifna::table>
