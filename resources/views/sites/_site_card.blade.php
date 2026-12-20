@props(['site'])
@php
    $card = app(\App\Services\SiteCardSummary::class)->for($site);
    $deployTone = ['danger' => 'text-danger-fg', 'running' => 'text-info-fg'][$card['deploy']['tone']] ?? 'text-fg-muted';
    $needCount = count($card['needs']);
@endphp
<article aria-labelledby="site-card-{{ $site->id }}" data-site-card="{{ $site->slug }}" data-site-hosting="{{ strtolower($card['hosting']) }}"
    class="relative flex min-w-0 flex-col rounded-card border border-line bg-surface shadow-surface transition-colors hover:border-line-strong focus-within:border-line-strong">
    <div class="flex items-start gap-3 p-4">
        <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-control bg-subtle text-xs font-semibold text-fg-muted"
            aria-hidden="true">{{ $card['initials'] }}</span>
        <div class="min-w-0 flex-1">
            <h3 id="site-card-{{ $site->id }}" class="text-base font-semibold leading-snug text-fg [overflow-wrap:anywhere]">
                {{-- The link stretches over the whole card; actions inside the card sit above it. --}}
                <a href="{{ route('sites.show', $site->slug) }}"
                    class="rounded-card after:absolute after:inset-0 after:rounded-card focus-visible:outline-none focus-visible:after:outline focus-visible:after:outline-2 focus-visible:after:outline-offset-2 focus-visible:after:outline-accent">{{ $site->name }}<span
                        class="sr-only">, open site overview</span></a>
            </h3>
            <p class="mt-0.5 font-mono text-xs text-fg-muted [overflow-wrap:anywhere]">{{ $card['host'] }}</p>
            <p class="mt-1.5 text-xs text-fg-muted"><span class="font-medium text-fg">{{ $card['hosting'] }}</span> · {{ $card['plan'] }}</p>
        </div>
        <iconify-icon icon="lucide:chevron-right" class="mt-1 flex-shrink-0 text-lg text-fg-subtle" aria-hidden="true"></iconify-icon>
    </div>

    <dl class="flex flex-wrap gap-x-5 gap-y-1.5 border-t border-line px-4 py-3 text-sm">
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
    </dl>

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
        <div class="mt-auto rounded-b-card border-t border-warning-line bg-warning-soft/60 px-4 py-1">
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
        </div>
    @endif
</article>
