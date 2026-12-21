{{-- What changed recently, from SiteOverview::recent(): deployments and recorded actions together, newest first. --}}
@if ($recent === [])
    <p class="text-fg-muted">{{ $emptyText ?? 'Nothing yet. Deploys, backups and syncs appear here as they happen.' }}</p>
@else
    <x-lifna::timeline label="Recent activity">
        @foreach ($recent as $item)
            <x-lifna::timeline-item :title="$item['title']" :status="$item['status']" :label="$item['label']" :time="$item['time']" :last="$loop->last">
                {{ $item['detail'] }}
                @if ($item['href'])
                    <x-lifna::link :href="$item['href']" :subtle="true" class="ml-1 text-xs">Details<span class="sr-only">:
                            {{ $item['title'] }}</span></x-lifna::link>
                @endif
            </x-lifna::timeline-item>
        @endforeach
    </x-lifna::timeline>
@endif
