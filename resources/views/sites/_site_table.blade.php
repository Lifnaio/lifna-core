<x-lifna::table caption="Sites">
    <thead>
        <tr class="border-b border-line text-left text-xs text-fg-muted">
            <th scope="col" class="px-4 py-2.5 font-medium">Site</th>
            <th scope="col" class="px-4 py-2.5 font-medium">Health</th>
            <th scope="col" class="px-4 py-2.5 font-medium">Production deploy</th>
            <th scope="col" class="px-4 py-2.5 font-medium max-lg:hidden">Server</th>
            <th scope="col" class="px-4 py-2.5 font-medium">Attention</th>
        </tr>
    </thead>
    <tbody class="divide-y divide-line">
        @foreach ($sites as $site)
            @php
                $card = $cards[$site->id];
                $need = $card['needs'][0] ?? null;
            @endphp
            <tr id="site-card-{{ $site->id }}" data-site-card="{{ $site->slug }}" data-site-hosting="{{ $site->isDedicated() ? 'dedicated' : 'shared' }}">
                <th scope="row" class="max-w-xs px-4 py-2.5 text-left font-normal">
                    <span class="flex items-center gap-3">
                        @include('sites._site_icon', ['initials' => $card['initials'], 'size' => 'h-8 w-8'])
                        <span class="min-w-0">
                            <a href="{{ route('sites.show', $site->slug) }}" class="block truncate font-medium text-fg hover:underline hover:underline-offset-4"
                                title="{{ $site->name }}">{{ $site->name }}</a>
                            <span class="block truncate font-mono text-xs text-fg-muted" title="{{ $card['host'] }}">{{ $card['host'] }}</span>
                        </span>
                    </span>
                </th>
                <td class="px-4 py-2.5" data-label="Health">
                    <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-fg"><x-lifna::status-dot :tone="$card['health']['tone']"
                            :label="$card['health']['label']" />{{ $card['health']['label'] }}</span>
                </td>
                <td class="px-4 py-2.5" data-label="Production deploy">
                    {{-- The Attention column says which deployment failed, so this one only gives the state. --}}
                    <span
                        class="block whitespace-nowrap {{ $card['deploy']['tone'] === 'danger' ? 'text-danger-fg' : 'text-fg' }}">{{ $card['deploy']['tone'] === 'danger' ? 'Failed' : $card['deploy']['label'] }}</span>
                    @if ($card['deploy']['when'])
                        <span class="block whitespace-nowrap text-xs text-fg-muted">{{ $card['deploy']['when'] }}</span>
                    @endif
                </td>
                <td class="px-4 py-2.5 max-lg:hidden" data-label="Server">
                    @if ($card['server_name'])
                        <span class="whitespace-nowrap font-mono text-xs text-fg">{{ $card['server_name'] }}</span>
                    @else
                        <span class="text-fg-muted">{{ $card['hosting'] }}</span>
                    @endif
                </td>
                <td class="px-4 py-2.5" data-label="Attention">
                    @if ($need)
                        <span class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 lg:flex-nowrap" data-site-{{ $need['key'] }}>
                            <span class="flex min-w-0 items-start gap-2 text-fg">
                                <iconify-icon icon="{{ $need['icon'] }}" class="mt-0.5 flex-shrink-0 text-base text-warning-fg"
                                    aria-hidden="true"></iconify-icon>
                                <span title="{{ $need['text'] }}">{{ $need['short'] }}
                                    @include('sites._other_needs', ['needs' => $card['needs']])
                                </span>
                            </span>
                            <x-lifna::button variant="secondary" size="sm" :href="$need['href']" class="flex-shrink-0 max-sm:min-h-11"
                                aria-label="{{ $need['action'] }} for {{ $site->name }}">{{ $need['action'] }}</x-lifna::button>
                        </span>
                    @else
                        <span class="text-fg-muted">None</span>
                    @endif
                </td>
            </tr>
        @endforeach
    </tbody>
</x-lifna::table>
