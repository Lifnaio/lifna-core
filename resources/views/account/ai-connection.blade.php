@php
    $app = $grant->client?->name ?? 'AI assistant';
    $outcomes = ['ok' => ['Done', 'success'], 'denied' => ['Refused', 'warning'], 'error' => ['Failed', 'danger']];
    $ends = $grant->expires_at ? ($grant->hasExpired() ? 'Ended ' : 'Ends ') . $grant->expires_at->toFormattedDateString() . '.' : '';
@endphp
<x-app-layout :title="$app . ' activity'">
    <x-page-header :title="$app" :subtitle="'Everything this connection has looked at or done in Lifna, newest first. ' . $ends">
        <x-slot:actions>
            <x-lifna::button variant="secondary" :href="route('account.show', ['tab' => 'connected'])">Back to connections</x-lifna::button>
        </x-slot:actions>
    </x-page-header>

    @if ($calls->isEmpty())
        <x-card>
            <p class="text-sm text-fg-muted" data-ai-activity-empty>{{ $app }} hasn't used this connection yet.</p>
        </x-card>
    @else
        <x-lifna::table :caption="'Activity for ' . $app" data-ai-activity>
            <thead class="border-b border-line text-left text-xs text-fg-muted">
                <tr>
                    <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">What</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Site</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">Result</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($calls as $call)
                    @php
                        [$word, $tone] = $outcomes[$call->outcome] ?? [ucfirst($call->outcome), 'neutral'];
                    @endphp
                    <tr class="align-top" data-ai-activity-row>
                        <td class="whitespace-nowrap px-4 py-3 text-fg-muted" title="{{ $call->created_at?->toDayDateTimeString() }}">
                            {{ $call->created_at?->diffForHumans() }}</td>
                        <td data-primary class="px-4 py-3"><span class="font-mono text-xs text-fg">{{ $call->tool }}</span></td>
                        <td class="px-4 py-3 text-fg-muted">{{ $call->site?->name ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <x-lifna::badge :tone="$tone">{{ $word }}</x-lifna::badge>
                            @if ($call->message)
                                <span class="mt-0.5 block text-xs text-fg-muted">{{ $call->message }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-lifna::table>
    @endif
</x-app-layout>
