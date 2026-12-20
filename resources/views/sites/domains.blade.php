<x-app-layout :title="$site->name . ' domains'" :currentSite="$site">
    <x-page-header title="Domains" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Domains'],
    ]">
        <x-slot:meta>
            <span>The addresses visitors use to reach the live site.</span>
        </x-slot:meta>
    </x-page-header>

    <div class="mb-6 rounded-card border border-line bg-surface p-4 shadow-surface" data-default-address>
        <p class="text-xs text-fg-muted">Live address</p>
        <a href="{{ $site->main_url }}" target="_blank" rel="noopener"
            class="mt-1 inline-flex max-w-full items-center gap-1 break-all text-sm font-medium text-accent-fg hover:underline">
            {{ $site->main_url }}
            <iconify-icon icon="lucide:external-link" class="text-xs" aria-hidden="true"></iconify-icon>
            <span class="sr-only">(opens in a new tab)</span>
        </a>
        <p class="mt-1 text-xs text-fg-muted">Where visitors reach the site today.</p>
    </div>

    @include('sites.partials.domains-card', ['site' => $site])
</x-app-layout>
