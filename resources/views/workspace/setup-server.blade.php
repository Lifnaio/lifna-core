@php
    $names = array_column($providers, 'label');
    $where = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' or ' . end($names) : $names[0] ?? '';
    $covers =
        $limit === null
            ? ''
            : ($limit === 1
                ? ' It covers one server, and several websites can share it.'
                : ' It covers up to ' . $limit . ' servers, and several websites can share each one.');
    $createFirst = $provider !== null && $provider !== 'manual' && isset($providers[$provider]);
    $simulated = \App\Services\Demo\DemoMode::enabled();
@endphp
<x-app-layout title="Set up Lifna">
    <div class="mx-auto max-w-3xl">
        <x-lifna::steps :steps="['Workspace', 'Plan', 'Server', 'Website']" :current="2" class="mb-8" label="Setting up" />
        <x-lifna::page-header title="Your websites need a server" :subtitle="($onTrial ? 'Your trial has started.' : 'Your plan is ready.') . $covers" />
        <div class="{{ $allowConnect ? 'grid gap-4 sm:grid-cols-2' : '' }}">
            <section class="flex flex-col rounded-card border border-line bg-surface p-5 shadow-surface">
                <h2 class="font-semibold text-fg">{{ $allowConnect ? 'Let Lifna create one' : 'Add your first server' }}</h2>
                @if ($providers === [])
                    <p class="mt-1 flex-1 text-sm text-fg-muted">Servers can't be ordered here at the moment.</p>
                    @unless ($allowConnect)
                        <x-lifna::button class="mt-4 self-start" variant="secondary" :href="route('support.create')">Ask us about it</x-lifna::button>
                    @endunless
                @else
                    <p class="mt-1 flex-1 text-sm text-fg-muted">Lifna creates it at {{ $where }} and sets it up for Drupal. You see the price before you
                        order,
                        and it is billed through
                        Lifna.{{ $onTrial ? ' It is not part of the trial, so it is charged from the day it is created.' : '' }}</p>
                    <x-lifna::button class="mt-4 self-start" :href="route('servers.create', ['provider' => $createFirst ? $provider : array_key_first($providers), 'return_to' => 'sites.create'])">See servers and prices</x-lifna::button>
                @endif
            </section>
            @if ($allowConnect)
                <section class="flex flex-col rounded-card border border-line bg-surface p-5 shadow-surface">
                    <h2 class="font-semibold text-fg">{{ $simulated ? 'Add a demo server' : 'Connect a server you have' }}</h2>
                    <p class="mt-1 flex-1 text-sm text-fg-muted">
                        {{ $simulated ? 'It is simulated, joins at once and costs nothing.' : 'Any fresh Ubuntu 22.04 or 24.04 server. You run one command on it, and keep paying your provider directly.' }}
                    </p>
                    <x-lifna::button class="mt-4 self-start" :variant="$providers === [] ? 'primary' : 'secondary'"
                        :href="route('servers.create', ['provider' => 'manual', 'return_to' => 'sites.create'])">{{ $simulated ? 'Add a demo server' : 'Connect a server' }}</x-lifna::button>
                </section>
            @endif
        </div>
        <x-lifna::disclosure class="mt-6" title="What size of server do I need?" summary="At least 2 CPU cores and 4 GB of memory">
            <div class="px-4 py-4 text-sm text-fg-muted sm:px-5">
                <ul class="space-y-1.5" data-size-guide>
                    @foreach ($profiles as $profile)
                        <li><span class="font-medium text-fg">{{ $profile['label'] }}:</span> {{ $profile['cores'] }} CPU cores and {{ $profile['memory_gb'] }}
                            GB
                            of memory</li>
                    @endforeach
                </ul>
                <p class="mt-3">These are starting points. Lifna shows how full a server is, and you can move up a size later.</p>
            </div>
        </x-lifna::disclosure>
        <p class="mt-4 text-sm text-fg-muted"><x-lifna::link :href="route('sites.index')">Do this later</x-lifna::link></p>
    </div>
</x-app-layout>
