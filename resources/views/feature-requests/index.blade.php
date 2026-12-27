@php
    $version = config('lifna.app_version');
    $versionUrl = config('lifna.app_version_url');
@endphp
<x-app-layout title="Feature requests">
    <x-page-header title="Feature requests" subtitle="Vote for what Lifna should build next, or ask for something that isn't listed.">
        <x-slot:actions>
            <x-button href="#request" icon="lucide:lightbulb">Request a feature</x-button>
        </x-slot:actions>
    </x-page-header>

    <p class="mb-6 flex flex-wrap items-baseline gap-x-3 gap-y-1 rounded-card border border-line bg-surface px-4 py-3 text-sm" data-release>
        @if (filled($version))
            <span class="text-fg">You're on Lifna <strong class="font-semibold">{{ $version }}</strong></span>
            @if (filled($versionUrl))
                <x-lifna::link :href="$versionUrl" target="_blank" rel="noopener">What changed in this release</x-lifna::link>
            @endif
        @else
            <span class="text-fg">This version of Lifna has no release number.</span>
            <span class="text-fg-muted">It will show here from the first numbered release.</span>
        @endif
    </p>

    <div class="grid gap-8 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <section aria-labelledby="features-heading" class="min-w-0">
            <h2 id="features-heading" class="mb-3 text-sm font-semibold text-fg">Ideas we're considering</h2>
            @if ($features === null)
                <x-card>
                    <x-empty-state icon="lucide:cloud-off" title="The list can't be loaded right now"
                        description="It comes from GitHub, which isn't answering. Try again in a few minutes. You can still send a request." />
                </x-card>
            @elseif ($features === [])
                <x-card>
                    <x-empty-state icon="lucide:lightbulb" title="Nothing to vote on yet" description="Send the first request and we'll read it." />
                </x-card>
            @else
                <ul class="divide-y divide-line rounded-card border border-line bg-surface" data-features>
                    @foreach ($features as $feature)
                        <li id="feature-{{ $feature['number'] }}" class="flex scroll-mt-6 items-start gap-4 p-4">
                            <form method="POST" action="{{ route('feature-requests.vote', $feature['number']) }}" class="shrink-0">
                                @csrf
                                @if ($feature['voted'])
                                    @method('DELETE')
                                @endif
                                <button type="submit" aria-pressed="{{ $feature['voted'] ? 'true' : 'false' }}"
                                    aria-label="Vote for {{ $feature['title'] }}, {{ $feature['votes'] }} {{ Str::plural('vote', $feature['votes']) }}"
                                    @class([
                                        'flex w-14 flex-col items-center rounded-control border px-2 py-1.5 text-sm font-medium',
                                        'border-accent-line bg-accent-soft text-accent-fg' => $feature['voted'],
                                        'border-line bg-surface text-fg hover:border-line-strong hover:bg-subtle' => !$feature[
                                            'voted'
                                        ],
                                    ])>
                                    <iconify-icon icon="lucide:chevron-up" aria-hidden="true"></iconify-icon>
                                    <span class="tabular-nums">{{ $feature['votes'] }}</span>
                                </button>
                            </form>
                            <div class="min-w-0 flex-1">
                                <h3 class="font-medium text-fg">{{ $feature['title'] }}</h3>
                                @if ($feature['summary'] !== '')
                                    <p class="mt-1 text-sm text-fg-muted">{{ $feature['summary'] }}</p>
                                @endif
                                <p class="mt-2 flex flex-wrap gap-x-3 text-xs text-fg-muted">
                                    @if ($feature['voted'])
                                        <span>You voted for this</span>
                                    @endif
                                    <a href="{{ $feature['url'] }}" target="_blank" rel="noopener" class="underline underline-offset-2 hover:text-fg">View on
                                        GitHub<span class="sr-only">: {{ $feature['title'] }}</span></a>
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-3 text-xs text-fg-muted">Votes help us decide what comes first. They aren't a promise that something will be built.</p>
            @endif
        </section>

        <div class="min-w-0 space-y-8">
            <section id="request" aria-labelledby="request-heading" class="scroll-mt-6">
                <h2 id="request-heading" class="mb-3 text-sm font-semibold text-fg">Request a feature</h2>
                <form method="POST" action="{{ route('feature-requests.store') }}" class="space-y-4 rounded-card border border-line bg-surface p-4">
                    <div>
                        <x-lifna::label for="title">What would you like?</x-lifna::label>
                        <x-lifna::input id="title" name="title" required maxlength="120" :value="old('title')" :error="$errors->get('title')" />
                    </div>
                    <div>
                        <x-lifna::label for="details">What would it help you do?</x-lifna::label>
                        <x-lifna::textarea id="details" name="details" rows="5" required maxlength="5000" :error="$errors->get('details')"
                            hint="Only the Lifna team reads this. If we add it to the public list, we write it in our own words without your name or sites.">{{ old('details') }}</x-lifna::textarea>
                    </div>
                    <x-button type="submit" icon="lucide:send">Send request</x-button>
                    @csrf
                </form>
                <p class="mt-3 text-xs text-fg-muted">Is something broken? <x-lifna::link :href="route('support.create')">Contact support</x-lifna::link> instead.</p>
            </section>

            @if ($mine->isNotEmpty())
                <section aria-labelledby="mine-heading">
                    <h2 id="mine-heading" class="mb-3 text-sm font-semibold text-fg">Your requests</h2>
                    <ul class="divide-y divide-line rounded-card border border-line bg-surface" data-my-requests>
                        @foreach ($mine as $item)
                            @php([$label, $tone] = $item->statusBadge())
                            <li class="space-y-1.5 p-4 text-sm">
                                <p class="font-medium text-fg">{{ $item->title }}</p>
                                <p class="flex flex-wrap items-center gap-2 text-xs text-fg-muted">
                                    <x-badge :tone="$tone">{{ $label }}</x-badge>
                                    <span>Sent {{ $item->created_at->diffForHumans() }}</span>
                                    @if ($item->issue_number)
                                        <a href="{{ $backlog->issueUrl($item->issue_number) }}" target="_blank" rel="noopener"
                                            class="underline underline-offset-2 hover:text-fg">View on GitHub<span class="sr-only">:
                                                {{ $item->title }}</span></a>
                                    @endif
                                </p>
                                @if ($item->reply)
                                    <p class="whitespace-pre-line text-fg-muted">{{ $item->reply }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
