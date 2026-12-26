@php
    $giver = $transfer?->requester?->name ?? 'Someone';
    $possible = collect($choices)->contains(fn(array $choice): bool => $choice['refusal'] === null);
    $cores = $server?->capacity['cpu_cores'] ?? null;
    $memory = $server?->capacity['memory_bytes'] ?? null;
    $spec = $server
        ? implode(
            ' · ',
            array_filter([
                $server->provider === 'manual' ? 'Their own machine' : $server->providerLabel(),
                $server->provider_location,
                $server->provider_server_type,
                is_numeric($cores) ? (int) $cores . ' vCPU' : null,
                is_numeric($memory) ? round($memory / 1024 ** 3) . ' GB memory' : null,
            ]),
        )
        : '';
@endphp
<x-app-layout title="Server offer">
    <div class="mx-auto max-w-2xl pt-4" data-server-offer>
        @if (!$transfer)
            <x-lifna::empty-state :level="1" icon="lucide:mail-x" title="This offer is no longer open"
                description="It expired, was cancelled or has been answered. Ask the person who sent it for a new one." />
        @elseif (!$mine)
            <x-lifna::alert tone="warning" :live="false" title="This offer is for another account">
                You’re signed in as {{ auth()->user()->email }}. Sign in with the address the email was sent to.
            </x-lifna::alert>
        @else
            <x-lifna::page-header :title="$giver . ' is offering you ' . $server->name" :subtitle="$spec" />

            <section class="rounded-card border border-line bg-surface p-5 shadow-surface" aria-labelledby="offer-effects">
                <h2 id="offer-effects" class="text-sm font-semibold text-fg">If you accept</h2>
                <ul class="mt-3 list-disc space-y-2 pl-4 text-sm text-fg-muted">
                    <li>{{ $sites->isEmpty() ? 'You own the server. It has no sites on it.' : 'You own the server and ' . ($sites->count() === 1 ? 'the site' : 'the ' . $sites->count() . ' sites') . ' on it: ' . $sites->pluck('name')->join(', ', ' and ') . '.' }}
                    </li>
                    <li>{{ $server->costIsPassedThrough() ? 'You are billed for it from today.' : 'It is paid for at its provider, not through Lifna. Agree with ' . $giver . ' who does that.' }}
                    </li>
                    @if ($biggerSize)
                        <li>It is on a bigger size for now, and is due back down to {{ $biggerSize->from_server_type }} on {{ $biggerSize->endsLabel() }}
                            ({{ $biggerSize->zoneLabel() }}). Its cost goes down then too.</li>
                    @endif
                    @if ($server->autoscale_enabled)
                        <li>Auto resize is on, so its size and cost can go up. You can turn it off once it’s yours.</li>
                    @endif
                    <li>Sites stay online. {{ $giver }} loses access, unless they are in the workspace you choose.</li>
                    <li>Each site keeps its present repository. Connect your GitHub account if a deploy can’t reach it.</li>
                </ul>
            </section>

            <form method="POST" action="{{ route('server-offers.accept', $token) }}" class="mt-6" id="accept-offer">
                <fieldset>
                    <legend class="mb-3 text-sm font-semibold text-fg">Which workspace should it join?</legend>
                    <div class="space-y-2">@include('servers._transfer_choices')</div>
                    @error('to')
                        <x-lifna::field-error id="to-error" :messages="[$message]" />
                    @enderror
                </fieldset>
                @unless ($possible)
                    <p class="mt-3 text-sm text-fg-muted">Put that right, then open the link in the email again. It works until
                        {{ $transfer->expires_at->format('j F') }}. <x-lifna::link :href="route('workspace.subscription')">See plans</x-lifna::link></p>
                @endunless
                @csrf
            </form>
            <div class="mt-6 flex flex-wrap gap-3">
                @if ($possible)
                    <x-lifna::button form="accept-offer">Accept server</x-lifna::button>
                @endif
                <form method="POST" action="{{ route('server-offers.decline', $token) }}">
                    <x-lifna::button variant="secondary">Decline</x-lifna::button>
                    @csrf
                </form>
            </div>
        @endif
    </div>
</x-app-layout>
