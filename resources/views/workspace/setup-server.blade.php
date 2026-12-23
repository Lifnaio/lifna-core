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
@endphp
<x-app-layout title="Set up Lifna">
    <div class="mx-auto max-w-3xl">
        <x-lifna::steps :steps="['Workspace', 'Plan', 'Server', 'Website']" :current="2" class="mb-8" label="Setting up" />
        <x-lifna::page-header title="Where should your websites run?" :subtitle="($onTrial ? 'Your trial has started.' : 'Your plan is ready.') . $covers" />
        <div class="grid gap-4 sm:grid-cols-2">
            <section class="flex flex-col rounded-card border border-line bg-surface p-5 shadow-surface">
                <h2 class="font-semibold text-fg">Connect a server you have</h2>
                <p class="mt-1 flex-1 text-sm text-fg-muted">Any fresh Ubuntu 22.04 or 24.04 server. You run one command on it, and keep paying your provider
                    directly.</p>
                <x-lifna::button class="mt-4 self-start" :variant="$createFirst ? 'secondary' : 'primary'" :href="route('servers.create', ['provider' => 'manual', 'return_to' => 'sites.create'])">Connect a server</x-lifna::button>
            </section>
            <section class="flex flex-col rounded-card border border-line bg-surface p-5 shadow-surface">
                <h2 class="font-semibold text-fg">Let Lifna create one</h2>
                @if ($providers === [])
                    <p class="mt-1 flex-1 text-sm text-fg-muted">Creating servers is not switched on for this install yet. You can connect one of your own
                        today.</p>
                @else
                    <p class="mt-1 flex-1 text-sm text-fg-muted">At {{ $where }}. You see the price before you order, and it is billed through
                        Lifna.{{ $onTrial ? ' It is not part of the trial.' : '' }}</p>
                    <x-lifna::button class="mt-4 self-start" :variant="$createFirst ? 'primary' : 'secondary'" :href="route('servers.create', ['provider' => $createFirst ? $provider : array_key_first($providers), 'return_to' => 'sites.create'])">See servers and prices</x-lifna::button>
                @endif
            </section>
        </div>
        <x-lifna::disclosure class="mt-6" title="What size of server do I need?" summary="At least 2 CPU cores and 4 GB of memory">How many websites a server
            can run depends on their
            traffic and size. Start small: Lifna shows how full it is, and you can move up a size later.</x-lifna::disclosure>
        <p class="mt-4 text-sm text-fg-muted"><x-lifna::link :href="route('sites.index')">Do this later</x-lifna::link></p>
    </div>
</x-app-layout>
