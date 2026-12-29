{{--
    Everything on this site that is waiting for a person, once each. The list is SiteCardSummary's, the same one the
    Sites page counts and filters by. A release and a security update carry a little more here, because they can be
    acted on from this page.
--}}
@php
    $overviewUrl = route('sites.show', $site->slug);
    $release = $prodEnv && $prodPendingDeploys->isNotEmpty() ? $prodPendingDeploys->first() : null;
    $moreReleases = $prodPendingDeploys->count() - 1;
    $attention = $needs->isNotEmpty() || $trialNeedsYou;
@endphp
<section aria-labelledby="needs-h" class="mb-6" data-site-needs>
    @if (!$attention)
        <h2 id="needs-h" class="sr-only">Needs attention</h2>
        <p class="flex items-center gap-2 text-sm text-fg-muted" data-site-needs-nothing>
            <iconify-icon icon="lucide:circle-check" class="flex-shrink-0 text-base text-success-fg" aria-hidden="true"></iconify-icon>
            {{ $site->status === 'provisioning' ? 'Nothing for you to do while Lifna sets this up.' : 'Nothing needs your attention.' }}
        </p>
    @else
        <h2 id="needs-h" class="mb-3 text-sm font-semibold text-fg">Needs attention</h2>
        <ul class="divide-y divide-line rounded-card border border-line bg-surface">
            @foreach ($needs as $need)
                @continue(str_starts_with($need['key'], 'security-') && $securityReviews !== [])
                @php
                    $serious = in_array($need['key'], ['setup-failed', 'not-responding', 'deploy-failed', 'server-offline'], true);
                    $isRelease = $need['key'] === 'deploy-ready' && $release;
                @endphp
                <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" data-site-need="{{ $need['key'] }}"
                    @if ($isRelease) data-site-pending-deploy @endif>
                    <div class="flex min-w-0 flex-1 basis-64 items-start gap-3">
                        <iconify-icon icon="{{ $need['icon'] }}" @class([
                            'mt-0.5 flex-shrink-0 text-base',
                            'text-danger-fg' => $serious,
                            'text-warning-fg' => !$serious,
                        ]) aria-hidden="true"></iconify-icon>
                        <div class="min-w-0">
                            @if ($isRelease)
                                <p class="font-medium text-fg">
                                    {{ $prodPendingDeploys->count() . ' ' . str('change')->plural($prodPendingDeploys->count()) . ' ready to deploy to Production' }}
                                </p>
                                <p class="mt-0.5 break-words text-fg-muted">
                                    {{ \Illuminate\Support\Str::limit(strtok((string) ($release->commit_message ?? $release->branch), "\n"), 80) }}
                                    · <span class="font-mono text-xs">{{ substr($release->commit_hash ?? '', 0, 7) ?: 'no commit' }}</span>
                                    · pushed {{ $release->created_at->diffForHumans() }}{{ $moreReleases > 0 ? ', and ' . $moreReleases . ' more' : '' }}
                                </p>
                            @else
                                <p class="font-medium text-fg">{{ $need['short'] }}</p>
                                <p class="mt-0.5 break-words text-fg-muted">{{ $need['text'] }}</p>
                            @endif
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if ($isRelease)
                            <x-button variant="ghost" :href="$need['href']">See changes</x-button>
                            @can('deploy', $site)
                                <form method="POST" action="{{ route('deployments.release-queue', [$site->slug, $prodEnv->slug]) }}" data-deploy-form>
                                    @csrf
                                    <x-button type="submit" variant="secondary" icon="lucide:rocket" :disabled="$prodEnv->status === 'deploying'">
                                        {{ $prodEnv->status === 'deploying' ? 'Deploy in progress' : 'Release to Production' }}
                                    </x-button>
                                </form>
                            @endcan
                        @else
                            @if ($need['key'] === 'installer' && Gate::allows('update', $site))
                                <form method="POST" action="{{ route('environments.restart-installer', [$site->slug, $prodEnv->slug]) }}"
                                    data-confirm="Anything the Drupal installer has already set up is removed." data-confirm-title="Start the installer over?"
                                    data-confirm-label="Start over">
                                    @csrf
                                    <x-button type="submit" variant="ghost" icon="lucide:rotate-ccw"
                                        title="Use this if the installer says it can only be continued in the browser session that started it">Start
                                        over</x-button>
                                </form>
                            @endif
                            @if ($need['key'] === 'bring-data' && $prodEnv)
                                <x-button variant="ghost" icon="lucide:external-link" :href="route('environments.open', [$site->slug, $prodEnv->slug])" target="_blank" rel="noopener"
                                    title="For a site with no existing database">Install Drupal instead</x-button>
                            @endif
                            @if ($need['href'] !== $overviewUrl)
                                <x-button variant="secondary" :href="$need['href']" :target="$need['key'] === 'installer' ? '_blank' : null" :rel="$need['key'] === 'installer' ? 'noopener' : null">{{ $need['action'] }}</x-button>
                            @endif
                        @endif
                    </div>
                </li>
            @endforeach
            @foreach ($securityReviews as $review)
                <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" data-site-security-review>
                    <div class="flex min-w-0 flex-1 basis-64 items-start gap-3">
                        <iconify-icon icon="lucide:shield-alert" class="mt-0.5 flex-shrink-0 text-base text-warning-fg" aria-hidden="true"></iconify-icon>
                        <div class="min-w-0">
                            <p class="flex flex-wrap items-center gap-2 font-medium text-fg">{{ $review['heading'] }}
                                @if ($review['severity'])
                                    <x-lifna::badge :tone="in_array($review['severity'], ['critical', 'high'], true) ? 'danger' : 'warning'">{{ ucfirst($review['severity']) }}</x-lifna::badge>
                                @endif
                            </p>
                            <p class="mt-0.5 break-words text-fg-muted"><span class="font-mono text-xs">{{ $review['title'] }}</span> ·
                                {{ $review['detail'] }}</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if ($review['preview'])
                            <x-button variant="ghost" icon="lucide:external-link" :href="$review['preview']" target="_blank" rel="noopener">Open preview</x-button>
                        @endif
                        <x-button variant="secondary" :href="$review['review']">{{ $review['blocked'] ? 'See why' : 'Review' }}</x-button>
                    </div>
                </li>
            @endforeach
            @if ($trialNeedsYou)
                <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" data-site-trial-step>
                    <div class="flex min-w-0 flex-1 basis-64 items-start gap-3">
                        <iconify-icon icon="lucide:credit-card" class="mt-0.5 flex-shrink-0 text-base text-warning-fg" aria-hidden="true"></iconify-icon>
                        <div class="min-w-0">
                            <p class="font-medium text-fg">
                                {{ $isFreeTrial ? 'The free trial ends in ' . $trialDaysLeft . ' ' . str('day')->plural($trialDaysLeft) : 'The free trial has ended' }}
                            </p>
                            <p class="mt-0.5 text-fg-muted">This site is on the earlier per-site plan. Activate its Live plan to keep it and connect your
                                domain.</p>
                        </div>
                    </div>
                    @can('update', $site)
                        <x-button variant="secondary" :href="route('sites.settings', $site->slug) . '#plan'">See the plan</x-button>
                    @endcan
                </li>
            @endif
        </ul>
    @endif
</section>
