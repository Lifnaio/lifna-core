@php
    $card ??= app(\App\Services\SiteCardSummary::class)->for($site);
    $deployTone = ['danger' => 'text-danger-fg', 'running' => 'text-info-fg'][$card['deploy']['tone']] ?? 'text-fg';
    $need = $card['needs'][0] ?? null;
    $more = count($card['needs']) - 1;
@endphp
{{-- Every card has the same three parts at the same height, so a page of them can be read down the columns. The server's own
     load belongs on the server's page; it only appears here, as something to look at, when it could affect this site. --}}
<x-lifna::entity-card :level="$level ?? 3" :title="$site->name" :href="route('sites.show', $site->slug)" :id="'site-card-' . $site->id" :meta="$card['host']"
    link-hint="open site overview" data-site-card="{{ $site->slug }}" data-site-hosting="{{ $site->isDedicated() ? 'dedicated' : 'shared' }}">
    <x-slot:media>
        @include('sites._site_icon', ['initials' => $card['initials']])
    </x-slot:media>

    <dl class="grid flex-1 grid-cols-[auto_minmax(0,1fr)] content-start gap-x-4 gap-y-2 border-t border-line px-4 py-3 text-sm">
        <dt class="text-fg-muted">Health</dt>
        <dd class="flex min-w-0 items-center justify-end gap-1.5 text-fg"><x-lifna::status-dot :tone="$card['health']['tone']" :label="$card['health']['label']" />
            <span class="truncate">{{ $card['health']['label'] }}</span>
        </dd>
        <dt class="text-fg-muted">Production deploy</dt>
        <dd class="min-w-0 truncate text-right {{ $deployTone }}" title="{{ trim($card['deploy']['label'] . ' ' . $card['deploy']['when']) }}">
            {{ $card['deploy']['label'] }}@if ($card['deploy']['when'])
                <span class="text-fg-muted">{{ $card['deploy']['when'] }}</span>
            @endif
        </dd>
        <dt class="text-fg-muted">Server</dt>
        <dd class="min-w-0 truncate text-right text-fg" data-site-server>
            @if ($card['server_name'])
                <span class="font-mono text-xs">{{ $card['server_name'] }}</span>
            @else
                {{ $card['hosting'] }}
            @endif
        </dd>
    </dl>

    <div class="relative z-10 flex min-h-[3.75rem] items-center justify-between gap-3 rounded-b-card border-t border-line px-4 py-2.5 text-sm {{ $need ? 'bg-subtle/60' : '' }}">
        @if ($need)
            <p class="flex min-w-0 items-start gap-2 text-fg" data-site-{{ $need['key'] }}>
                <iconify-icon icon="{{ $need['icon'] }}" class="mt-0.5 flex-shrink-0 text-base text-warning-fg" aria-hidden="true"></iconify-icon>
                <span class="line-clamp-2">{{ $need['short'] }}@if ($more > 0)
                        <span class="text-fg-muted">+{{ $more }} more</span>
                    @endif
                </span>
            </p>
            <x-lifna::button variant="secondary" size="sm" :href="$need['href']" class="min-h-11 flex-shrink-0 sm:min-h-0"
                aria-label="{{ $need['action'] }} for {{ $site->name }}">{{ $need['action'] }}</x-lifna::button>
        @else
            <p class="text-fg-muted">Nothing needs attention</p>
        @endif
    </div>
</x-lifna::entity-card>
