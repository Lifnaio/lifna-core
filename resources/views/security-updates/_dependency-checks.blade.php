@php
    $jsResult = $javascriptAudit?->javascript_result;
    $jsAdvisories = collect(is_array($jsResult) ? $jsResult['advisories'] ?? [] : []);
    $jsLockfiles = is_array($jsResult) ? $jsResult['lockfiles'] ?? [] : [];
    $jsCheckedAt =
        is_array($jsResult) && is_string($jsResult['checked_at'] ?? null)
            ? \Carbon\CarbonImmutable::parse($jsResult['checked_at'])
            : $javascriptAudit?->completed_at;
    $eolStates = [
        'end_of_life' => ['tone' => 'danger', 'label' => 'End of life'],
        'ending_soon' => ['tone' => 'warning', 'label' => 'Ending soon'],
        'supported' => ['tone' => 'success', 'label' => 'Supported'],
        'unknown' => ['tone' => 'neutral', 'label' => 'Unknown'],
    ];
    $eolAttention = $runtimes->flatMap(fn($runtime) => $runtime['checks'])->whereIn('state', ['end_of_life', 'ending_soon']);
    $eolCount = $eolAttention->where('state', 'end_of_life')->count();
    $eolSummary = match (true) {
        $eolCount > 0 => $eolCount . ' past end of life',
        $eolAttention->isNotEmpty() => $eolAttention->count() . ' ending soon',
        $runtimes->isEmpty() => 'No running environments to check',
        default => 'Nothing ending soon',
    };
    $jsSummary = match (true) {
        !$javascriptAudit => 'Not checked yet',
        !is_array($jsResult) => 'The last audit failed',
        $jsLockfiles === [] => 'No lockfiles found',
        $jsAdvisories->isEmpty() => 'No known vulnerabilities',
        default => $jsAdvisories->count() .
            ' ' .
            Str::plural('vulnerability', $jsAdvisories->count()) .
            ' in ' .
            count($jsLockfiles) .
            ' ' .
            Str::plural('lockfile', count($jsLockfiles)),
    };
@endphp

<x-lifna::disclosure title="Supported versions" :level="2" :open="$eolCount > 0" :summary="$eolAttention->isEmpty() ? $eolSummary : null" data-end-of-life>
    @if ($eolAttention->isNotEmpty())
        <x-slot:aside>
            <x-lifna::badge :tone="$eolCount > 0 ? 'danger' : 'warning'">{{ $eolSummary }}</x-lifna::badge>
        </x-slot:aside>
    @endif
    <div class="p-4 sm:px-5">
        <p class="mb-3 text-xs text-fg-muted">Versions stop getting security fixes on their end-of-life date. Lifna warns
            {{ config('lifna.dependency_checks.eol_warning_days') }} days ahead.</p>
        @if ($eolAttention->isNotEmpty())
            <x-lifna::alert :tone="$eolCount > 0 ? 'danger' : 'warning'" :live="false" class="mb-3" data-end-of-life-attention>
                @if ($eolCount > 0)
                    {{ $eolCount }} {{ Str::plural('version', $eolCount) }} no longer {{ $eolCount === 1 ? 'gets' : 'get' }} security fixes. Upgrade
                    {{ $eolCount === 1 ? 'it' : 'them' }} as soon as you can.
                @else
                    {{ $eolAttention->count() }} {{ Str::plural('version', $eolAttention->count()) }}
                    {{ $eolAttention->count() === 1 ? 'reaches' : 'reach' }} end of life soon. Plan the upgrade now.
                @endif
            </x-lifna::alert>
        @endif
        @if ($runtimes->isEmpty())
            <p class="text-fg-muted">No running environments to check.</p>
        @else
            <div class="space-y-4">
                @foreach ($runtimes as $runtime)
                    <div data-end-of-life-environment="{{ $runtime['environment']->slug }}">
                        <h3 class="flex flex-wrap items-baseline justify-between gap-x-3 text-xs text-fg-muted">
                            @if ($runtimes->count() > 1)
                                <span class="font-medium">{{ app(\App\Services\SiteOverview::class)->environmentLabel($runtime['environment']) }}</span>
                            @endif
                            <span>{{ $runtime['environment']->runtime_versions_checked_at ? 'Checked ' . $runtime['environment']->runtime_versions_checked_at->diffForHumans() : 'Configured versions, not checked yet' }}</span>
                        </h3>
                        <dl class="divide-y divide-line">
                            @foreach ($runtime['checks'] as $check)
                                @php $state = $eolStates[$check['state']]; @endphp
                                <div class="flex flex-wrap items-baseline justify-between gap-x-4 py-2"
                                    data-end-of-life-check="{{ $check['key'] }}:{{ $check['state'] }}">
                                    <dt class="font-medium text-fg">
                                        {{ ['php' => 'PHP', 'drupal' => 'Drupal core', 'database' => 'Database', 'node' => 'Node.js'][$check['key']] ?? $check['label'] }}
                                    </dt>
                                    <dd class="flex items-center gap-1.5 text-fg-muted">
                                        @if ($check['version'])
                                            <x-lifna::status-dot :tone="$state['tone']" :label="$state['label']" />
                                            {{ $check['key'] === 'database' ? $check['label'] . ' ' : '' }}{{ $check['version'] }}{{ $check['detected'] ? '' : '*' }}
                                            ·
                                            @if ($check['eol'])
                                                {{ $check['state'] === 'end_of_life' ? 'Ended' : 'Supported until' }} {{ $check['eol']->format('j M Y') }}
                                            @elseif ($check['state'] === 'supported')
                                                No end date yet
                                            @else
                                                No end-of-life data for {{ $check['cycle'] ?? $check['version'] }}
                                            @endif
                                        @else
                                            Not checked yet
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endforeach
            </div>
            @if ($runtimes->contains(fn($runtime) => collect($runtime['checks'])->contains('detected', false)))
                <p class="mt-3 text-xs text-fg-muted">* Configured version. The next audit reads what is installed.</p>
            @endif
        @endif
    </div>
</x-lifna::disclosure>

<x-lifna::disclosure title="JavaScript audit" :level="2" :open="$javascriptAudit && !is_array($jsResult)" :summary="$jsSummary" data-javascript-audit>
    <div class="p-4 sm:px-5">
        <p class="mb-3 text-xs text-fg-muted">npm and Yarn lockfiles in production, checked against the npm advisory database.</p>
        @if (!$javascriptAudit)
            <p class="text-fg-muted">Not checked yet. The next audit also checks the site's theme and module JavaScript.</p>
        @elseif (!is_array($jsResult))
            <div data-javascript-audit-failed>
                <p class="flex items-center gap-1.5 font-medium text-fg"><x-lifna::status-dot tone="danger" label="Failed" />The last JavaScript audit failed.
                </p>
                <p class="mt-1 break-words text-fg-muted">{{ Str::limit((string) $javascriptAudit->javascript_failure, 300) }}</p>
            </div>
        @elseif ($jsLockfiles === [])
            <p class="text-fg-muted">No package-lock.json or yarn.lock found in the project root or custom themes, modules and profiles.</p>
        @elseif ($jsAdvisories->isEmpty())
            <p class="flex items-center gap-1.5 text-fg" data-javascript-secure>
                <x-lifna::status-dot tone="success" label="No known vulnerabilities" />
                No known vulnerabilities in {{ $jsResult['packages'] ?? 0 }} {{ Str::plural('package', $jsResult['packages'] ?? 0) }} across
                {{ count($jsLockfiles) }} {{ Str::plural('lockfile', count($jsLockfiles)) }}.
            </p>
        @else
            <p class="flex items-center gap-1.5 text-fg">
                <x-lifna::status-dot tone="warning" label="Vulnerabilities found" />
                {{ $jsAdvisories->count() }} {{ Str::plural('vulnerability', $jsAdvisories->count()) }} in {{ count($jsLockfiles) }}
                {{ Str::plural('lockfile', count($jsLockfiles)) }}.
            </p>
            <ul class="mt-3 divide-y divide-line border-y border-line">
                @foreach ($jsAdvisories as $advisory)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 py-2" data-javascript-advisory="{{ $advisory['package'] }}">
                        <span class="min-w-0">
                            <span class="font-mono text-xs font-medium text-fg">{{ $advisory['package'] }} {{ $advisory['version'] }}</span>
                            <span class="block text-xs text-fg-muted">
                                @if ($advisory['url'])
                                    <x-lifna::link :href="$advisory['url']" :external="true" :subtle="true">{{ $advisory['title'] }}</x-lifna::link>
                                @else
                                    {{ $advisory['title'] }}
                                @endif
                            </span>
                        </span>
                        <x-lifna::badge
                            :tone="['critical' => 'danger', 'high' => 'danger', 'medium' => 'warning', 'moderate' => 'warning'][$advisory['severity']] ??
                                'neutral'">{{ ucfirst($advisory['severity'] === 'medium' ? 'moderate' : $advisory['severity']) }}</x-lifna::badge>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-fg-muted">Lifna updates these within the version ranges in package.json and opens a pull request with the new lockfiles. When
                only a new major version fixes one, the run asks you to upgrade it yourself.</p>
        @endif
        @if (is_array($jsResult) && $jsLockfiles !== [])
            <ul class="mt-3 space-y-0.5">
                @foreach ($jsLockfiles as $lockfile)
                    <li class="break-all font-mono text-xs text-fg-muted">{{ $lockfile }}</li>
                @endforeach
            </ul>
        @endif
        @if ($jsCheckedAt && is_array($jsResult))
            <p class="mt-3 text-xs text-fg-muted">Checked {{ $jsCheckedAt->diffForHumans() }}.</p>
        @endif
    </div>
</x-lifna::disclosure>
