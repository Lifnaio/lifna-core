{{-- One row per package. Its advisories are folded, because one update clears all of them. Pass $status to add a column. --}}
@props(['rows', 'caption', 'status' => null, 'shown' => 8])
@php
    $tones = ['critical' => 'danger', 'high' => 'danger', 'medium' => 'warning', 'low' => 'neutral', 'unrated' => 'neutral'];
    $words = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Moderate', 'low' => 'Low', 'unrated' => 'Unrated'];
    // One leftover row is shorter than the button that would hide it.
    $folded = count($rows) > $shown + 1;
@endphp
<div {{ $attributes }} data-package-list>
    <x-lifna::table :caption="$caption">
        <thead class="border-b border-line text-left text-xs text-fg-muted">
            <tr>
                <th scope="col" class="px-4 py-2.5 font-medium">Package</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Severity</th>
                <th scope="col" class="px-4 py-2.5 font-medium">Update</th>
                @if ($status)
                    <th scope="col" class="px-4 py-2.5 font-medium">Status</th>
                @endif
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @foreach ($rows as $row)
                <tr class="align-top" data-pilot-package="{{ $row['package'] }}" @if ($folded && $loop->index >= $shown) data-package-extra @endif>
                    <td data-primary class="px-4 py-3">
                        <span class="break-all font-mono text-xs font-medium text-fg">{{ $row['package'] }}</span>
                        @if ($row['javascript'])
                            <span class="text-xs text-fg-muted">JavaScript</span>
                        @endif
                        @if ($row['findings']->count() === 1)
                            <span class="mt-0.5 block text-xs text-fg-muted">
                                @include('security-updates._advisory', ['finding' => $row['findings']->first()])
                            </span>
                        @else
                            <details class="group mt-0.5 text-xs">
                                <summary
                                    class="inline-flex cursor-pointer list-none items-center gap-1 rounded-control text-fg-muted hover:text-fg [&::-webkit-details-marker]:hidden">
                                    <iconify-icon icon="lucide:chevron-right" class="transition-transform group-open:rotate-90 motion-reduce:transition-none"
                                        aria-hidden="true"></iconify-icon>{{ $row['findings']->count() }} vulnerabilities: {{ $row['mix'] }}
                                </summary>
                                <ul class="mt-2 space-y-1.5 border-l border-line pl-3 text-fg-muted">
                                    @foreach ($row['findings'] as $finding)
                                        <li><span class="text-fg">{{ $words[$finding->normalisedSeverity()] ?? 'Unrated' }}</span>:
                                            @include('security-updates._advisory', ['finding' => $finding])</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    </td>
                    <td data-label="Severity" class="px-4 py-3"><x-lifna::badge :tone="$tones[$row['severity']] ?? 'neutral'">{{ $words[$row['severity']] ?? 'Unrated' }}</x-lifna::badge>
                    </td>
                    <td data-label="Update" class="px-4 py-3 font-mono text-xs">
                        <span>{{ $row['installed'] }}
                            @if ($row['fixed'])
                                {{ $row['installed'] ? 'to' : 'To' }} {{ $row['fixed'] }}
                            @else
                                <span class="font-sans text-fg-muted">{{ $status ? 'No fixed version yet' : 'Update not applied yet' }}</span>
                            @endif
                        </span>
                    </td>
                    @if ($status)
                        @php([$tone, $label, $url] = $status($row))
                        <td data-label="Status" class="px-4 py-3">
                            <span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot :tone="$tone" :label="$label" />
                                @if ($url)
                                    <x-lifna::link :href="$url" :subtle="true">{{ $label }}</x-lifna::link>
                                @else
                                    {{ $label }}
                                @endif
                            </span>
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-lifna::table>
    @if ($folded)
        <x-lifna::button size="sm" variant="secondary" type="button" class="mt-3 hidden" data-package-more aria-expanded="false"
            data-more="Show all {{ count($rows) }} packages" data-less="Show fewer packages">Show all {{ count($rows) }} packages</x-lifna::button>
        @once
            <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
                // Without scripts every row stays in view.
                document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[data-package-more]').forEach(button => {
                    const extra = button.closest('[data-package-list]').querySelectorAll('[data-package-extra]');
                    const show = open => {
                        extra.forEach(row => row.hidden = !open);
                        button.setAttribute('aria-expanded', String(open));
                        button.textContent = open ? button.dataset.less : button.dataset.more;
                    };
                    button.classList.remove('hidden');
                    button.addEventListener('click', () => show(button.getAttribute('aria-expanded') !== 'true'));
                    show(false);
                }));
            </script>
        @endonce
    @endif
</div>
