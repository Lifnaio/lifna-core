<p class="mt-1 text-fg-muted">Look the site over at its Lifna address{{ $isProduction ? ', then connect your domain when you are ready' : '' }}.</p>
<div class="mt-2 flex flex-wrap gap-x-4 gap-y-2">
    <x-lifna::link :href="route('environments.open', [$site->slug, $selectedEnvironment->slug])" target="_blank" rel="noopener">Open {{ $environmentName }}</x-lifna::link>
    @if ($isProduction)
        <x-lifna::link :href="route('sites.domains', $site->slug)">Connect your domain</x-lifna::link>
    @endif
</div>
