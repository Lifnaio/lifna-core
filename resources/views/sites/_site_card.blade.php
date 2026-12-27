@props(['site'])
@php
    $card = app(\App\Services\SiteCardSummary::class)->for($site);
    $deployTone = ['danger' => 'text-danger-fg', 'running' => 'text-info-fg'][$card['deploy']['tone']] ?? 'text-fg-muted';
    $needCount = count($card['needs']);
    $description = new \Illuminate\Support\HtmlString('<span class="font-medium text-fg">' . e($card['hosting']) . '</span> · ' . e($card['plan']));
@endphp
{{-- The card itself is lifna-ui's generic entity card. Everything about sites and hosting is filled in here. --}}
<x-lifna::entity-card :level="$level ?? 3" :title="$site->name" :href="route('sites.show', $site->slug)" :id="'site-card-' . $site->id" :meta="$card['host']" :description="$description" :initials="$card['initials']"
    link-hint="open site overview" data-site-card="{{ $site->slug }}" data-site-hosting="{{ $site->isDedicated() ? 'dedicated' : 'shared' }}">
    @if ($favicon = $site->favicon?->dataUri())
        {{-- White behind the icon: most are drawn for a light browser tab. --}}
        <x-slot:media>
            <span class="flex h-10 w-10 items-center justify-center rounded-control border border-line bg-white" aria-hidden="true" data-site-favicon>
                <img src="{{ $favicon }}" alt="" width="28" height="28" class="h-7 w-7 object-contain">
            </span>
        </x-slot:media>
    @endif
    <x-slot:facts>
        <div class="flex items-center gap-1.5">
            <dt class="sr-only">Health</dt>
            <dd class="flex items-center gap-1.5 text-fg">
                <x-lifna::status-dot :tone="$card['health']['tone']" :label="$card['health']['label']" />{{ $card['health']['label'] }}
            </dd>
        </div>
        <div class="flex items-center gap-1.5">
            <dt class="sr-only">Last deployment</dt>
            <dd class="flex items-center gap-1.5 {{ $deployTone }}">
                <iconify-icon icon="{{ $card['deploy']['icon'] }}"
                    class="text-base {{ $card['deploy']['tone'] === 'running' ? 'motion-safe:animate-spin' : '' }}" aria-hidden="true"></iconify-icon>
                <span>{{ $card['deploy']['label'] }}@if ($card['deploy']['when'])
                        <span class="text-fg-muted">{{ $card['deploy']['when'] }}</span>
                    @endif
                </span>
            </dd>
        </div>
        @if ($needCount > 0)
            <div class="flex items-center gap-1.5">
                <dt class="sr-only">Waiting for you</dt>
                <dd><x-lifna::badge tone="warning" icon="lucide:bell">{{ $needCount }} {{ $needCount === 1 ? 'needs' : 'need' }} you</x-lifna::badge></dd>
            </div>
        @endif
    </x-slot:facts>

    @if ($card['server'])
        <div class="border-t border-line px-4 py-3" data-site-server>
            <p class="mb-2 flex flex-wrap items-center gap-x-1.5 text-xs text-fg-muted">
                <iconify-icon icon="lucide:server" class="text-sm" aria-hidden="true"></iconify-icon>
                <span>Server <span class="font-mono text-fg">{{ $card['server']['name'] }}</span>, figures for the whole server</span>
            </p>
            <dl class="grid grid-cols-2 gap-3">
                @foreach ($card['server']['meters'] as $meter => $percent)
                    <div class="grid min-w-0 grid-cols-[1fr_auto] items-baseline gap-x-1 gap-y-1 text-xs">
                        <dt class="text-fg-muted">{{ $meter }}</dt>
                        <dd class="font-mono tabular-nums text-fg">{{ $percent }}%</dd>
                        <dd class="col-span-2">
                            <div class="h-1.5 overflow-hidden rounded-full bg-subtle forced-colors:border forced-colors:border-[CanvasText]" role="meter"
                                aria-label="{{ $meter }} used on server {{ $card['server']['name'] }}" aria-valuemin="0" aria-valuemax="100"
                                aria-valuenow="{{ $percent }}" aria-valuetext="{{ $percent }} percent">
                                <div class="h-full rounded-full bg-fg forced-colors:bg-[CanvasText]" style="width: {{ $percent }}%"></div>
                            </div>
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>
    @endif

    @if ($needCount > 0)
        <x-slot:attention>
            <ul role="list" class="divide-y divide-warning-line/60">
                @foreach ($card['needs'] as $need)
                    <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3" data-site-{{ $need['key'] }}>
                        <p class="flex min-w-0 flex-1 basis-56 items-start gap-2 text-sm text-fg">
                            <iconify-icon icon="{{ $need['icon'] }}" class="mt-0.5 flex-shrink-0 text-base text-warning-fg" aria-hidden="true"></iconify-icon>
                            <span>{{ $need['text'] }}</span>
                        </p>
                        <x-lifna::button variant="secondary" :href="$need['href']" class="relative z-10 min-h-11 sm:min-h-0"
                            aria-label="{{ $need['action'] }} for {{ $site->name }}">{{ $need['action'] }}</x-lifna::button>
                    </li>
                @endforeach
            </ul>
        </x-slot:attention>
    @endif
</x-lifna::entity-card>
