@php
    $jsResult = $javascriptAudit?->javascript_result;
    $jsAdvisories = collect(is_array($jsResult) ? $jsResult['advisories'] ?? [] : []);
    $jsLockfiles = is_array($jsResult) ? $jsResult['lockfiles'] ?? [] : [];
    $jsCheckedAt =
        is_array($jsResult) && is_string($jsResult['checked_at'] ?? null)
            ? \Carbon\CarbonImmutable::parse($jsResult['checked_at'])
            : $javascriptAudit?->completed_at;
    $jsSeverityTones = ['critical' => 'danger', 'high' => 'danger', 'medium' => 'warning', 'low' => 'info', 'unrated' => 'neutral'];
    $eolStates = [
        'end_of_life' => ['tone' => 'danger', 'label' => 'End of life', 'icon' => 'lucide:octagon-alert', 'color' => 'text-danger-fg'],
        'ending_soon' => ['tone' => 'warning', 'label' => 'Ending soon', 'icon' => 'lucide:clock-alert', 'color' => 'text-warning-fg'],
        'supported' => ['tone' => 'success', 'label' => 'Supported', 'icon' => 'lucide:circle-check', 'color' => 'text-success-fg'],
        'unknown' => ['tone' => 'neutral', 'label' => 'Unknown', 'icon' => 'lucide:circle-help', 'color' => 'text-fg-subtle'],
    ];
    $eolAttention = $runtimes->flatMap(fn($runtime) => $runtime['checks'])->whereIn('state', ['end_of_life', 'ending_soon']);
@endphp

<div class="mt-6 space-y-6">
    <x-card title="JavaScript packages"
        subtitle="npm and Yarn packages in production's package-lock.json and yarn.lock files, checked against the npm advisory database." data-javascript-audit>
        @if (!$javascriptAudit)
            <div class="flex items-center gap-3 rounded-lg bg-subtle p-4 text-sm text-fg-muted">
                <iconify-icon class="text-lg text-fg-subtle" icon="lucide:package-search"></iconify-icon>
                Not checked yet. The next audit also checks the site's theme and module JavaScript.
            </div>
        @elseif (!is_array($jsResult))
            <div class="flex items-start gap-3 rounded-lg bg-danger-soft p-4 text-sm text-danger-fg" data-javascript-audit-failed>
                <iconify-icon class="mt-0.5 text-lg text-danger" icon="lucide:circle-alert"></iconify-icon>
                <div class="min-w-0">
                    <p class="font-medium">The last JavaScript audit failed.</p>
                    <p class="mt-1 break-words text-danger-fg">{{ Str::limit((string) $javascriptAudit->javascript_failure, 300) }}</p>
                </div>
            </div>
        @elseif ($jsLockfiles === [])
            <div class="flex items-center gap-3 rounded-lg bg-subtle p-4 text-sm text-fg-muted">
                <iconify-icon class="text-lg text-fg-subtle" icon="lucide:package"></iconify-icon>
                No package-lock.json or yarn.lock found in the project root or custom themes, modules and profiles.
            </div>
        @elseif ($jsAdvisories->isEmpty())
            <div class="flex items-center gap-3 rounded-lg bg-success-soft p-4 text-sm text-success-fg" data-javascript-secure>
                <iconify-icon class="text-lg text-success-fg" icon="lucide:shield-check"></iconify-icon>
                No known vulnerabilities in {{ $jsResult['packages'] ?? 0 }} {{ Str::plural('package', $jsResult['packages'] ?? 0) }} across
                {{ count($jsLockfiles) }} {{ Str::plural('lockfile', count($jsLockfiles)) }}.
            </div>
        @else
            <div class="-mx-5 overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
                <table class="w-full min-w-[760px] text-left text-sm">
                    <thead class="border-y border-line bg-subtle/60 text-xs uppercase tracking-wide text-fg-muted">
                        <tr>
                            <th class="px-5 py-2 font-medium">Package</th>
                            <th class="px-3 py-2 font-medium">Advisory</th>
                            <th class="px-3 py-2 font-medium">Severity</th>
                            <th class="px-3 py-2 font-medium">Found in</th>
                            <th class="px-5 py-2 font-medium">Fix</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($jsAdvisories as $advisory)
                            <tr class="align-top" data-javascript-advisory="{{ $advisory['package'] }}">
                                <td class="px-5 py-3">
                                    <p class="font-mono text-[13px] font-medium text-fg">{{ $advisory['package'] }}</p>
                                    <p class="text-xs text-fg-muted">{{ $advisory['version'] }} installed · affects {{ $advisory['vulnerable_versions'] }}</p>
                                </td>
                                <td class="px-3 py-3 text-fg-muted">
                                    @if ($advisory['url'])
                                        <a class="font-medium text-accent-fg hover:text-accent-fg" href="{{ $advisory['url'] }}" target="_blank"
                                            rel="noopener noreferrer">{{ $advisory['title'] }}</a>
                                    @else
                                        {{ $advisory['title'] }}
                                    @endif
                                </td>
                                <td class="px-3 py-3"><x-badge :tone="$jsSeverityTones[$advisory['severity']] ?? 'neutral'">{{ $advisory['severity'] }}</x-badge></td>
                                <td class="px-3 py-3">
                                    @foreach ($advisory['lockfiles'] as $lockfile)
                                        <p class="whitespace-nowrap font-mono text-xs text-fg-muted">{{ $lockfile }}</p>
                                    @endforeach
                                </td>
                                <td class="px-5 py-3">
                                    @php $jsRun = $javascriptRuns->get($advisory['package'] . '|npm-' . $advisory['advisory_id'] . '|' . $advisory['version']); @endphp
                                    @if ($jsRun)
                                        <a class="inline-flex items-center gap-1.5 whitespace-nowrap"
                                            href="{{ route('security-updates.show', [$site->slug, $jsRun]) }}" data-javascript-run="{{ $jsRun->id }}">
                                            <x-badge :tone="$jsRun->state->tone()" :pulse="$jsRun->isInProgress()">{{ $jsRun->state->label() }}</x-badge>
                                            <span class="text-xs font-medium text-accent-fg">Run #{{ $jsRun->id }}</span>
                                        </a>
                                    @else
                                        <span class="text-xs text-fg-subtle">{{ $site->pilot_security_updates_enabled ? 'Next audit' : 'Updates off' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-4 text-xs text-fg-muted">
                Lifna updates these packages within the version ranges in package.json, tests the site and opens a pull request with the new lockfiles.
                When only a new major version fixes an advisory, the run asks you to upgrade by hand.
            </p>
        @endif
        @if ($jsCheckedAt && is_array($jsResult))
            <p class="mt-3 text-xs text-fg-subtle">Checked {{ $jsCheckedAt->diffForHumans() }}.</p>
        @endif
    </x-card>

    <x-card title="End of life"
        subtitle="Versions stop getting security fixes on their end-of-life date. Lifna warns {{ config('lifna.dependency_checks.eol_warning_days') }} days ahead."
        data-end-of-life>
        @if ($eolAttention->isNotEmpty())
            @php $eolCount = $eolAttention->where('state', 'end_of_life')->count(); @endphp
            <div class="mb-4 flex items-start gap-3 rounded-lg p-4 text-sm {{ $eolCount > 0 ? 'bg-danger-soft text-danger-fg' : 'bg-warning-soft text-warning-fg' }}"
                data-end-of-life-attention>
                <iconify-icon class="mt-0.5 text-lg {{ $eolCount > 0 ? 'text-danger' : 'text-warning' }}"
                    icon="{{ $eolCount > 0 ? 'lucide:octagon-alert' : 'lucide:clock-alert' }}"></iconify-icon>
                <p>
                    @if ($eolCount > 0)
                        {{ $eolCount }} {{ Str::plural('version', $eolCount) }} no longer {{ $eolCount === 1 ? 'gets' : 'get' }} security fixes. Upgrade
                        {{ $eolCount === 1 ? 'it' : 'them' }} as soon as you can.
                    @else
                        {{ $eolAttention->count() }} {{ Str::plural('version', $eolAttention->count()) }}
                        {{ $eolAttention->count() === 1 ? 'reaches' : 'reach' }} end of life soon. Plan the upgrade now.
                    @endif
                </p>
            </div>
        @endif

        @if ($runtimes->isEmpty())
            <p class="text-sm text-fg-muted">No running environments to check.</p>
        @else
            <div class="-mx-5 overflow-x-auto" tabindex="0" role="region" aria-label="Scrollable table">
                <table class="w-full min-w-[720px] text-left text-sm">
                    <thead class="border-y border-line bg-subtle/60 text-xs uppercase tracking-wide text-fg-muted">
                        <tr>
                            <th class="px-5 py-2 font-medium">Environment</th>
                            <th class="px-3 py-2 font-medium">PHP</th>
                            <th class="px-3 py-2 font-medium">Drupal core</th>
                            <th class="px-3 py-2 font-medium">Database</th>
                            <th class="px-5 py-2 font-medium">Node.js</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($runtimes as $runtime)
                            <tr class="align-top" data-end-of-life-environment="{{ $runtime['environment']->slug }}">
                                <td class="px-5 py-3">
                                    <p class="font-medium text-fg">{{ $runtime['environment']->name }}</p>
                                    <p class="text-xs text-fg-subtle">
                                        {{ $runtime['environment']->runtime_versions_checked_at ? 'Checked ' . $runtime['environment']->runtime_versions_checked_at->diffForHumans() : 'Configured versions, not checked yet' }}
                                    </p>
                                </td>
                                @foreach ($runtime['checks'] as $check)
                                    @php $state = $eolStates[$check['state']]; @endphp
                                    <td class="{{ $loop->last ? 'px-5' : 'px-3' }} py-3" data-end-of-life-check="{{ $check['key'] }}:{{ $check['state'] }}">
                                        @if ($check['version'])
                                            <div class="flex items-center gap-1.5">
                                                <iconify-icon class="flex-shrink-0 text-base {{ $state['color'] }}" icon="{{ $state['icon'] }}"
                                                    title="{{ $state['label'] }}"></iconify-icon>
                                                <span class="font-medium text-fg">
                                                    @if ($check['key'] === 'database')
                                                        {{ $check['label'] }}
                                                    @endif
                                                    {{ $check['version'] }}
                                                </span>
                                                @unless ($check['detected'])
                                                    <span class="text-xs text-fg-subtle"
                                                        title="Configured by Lifna; the next audit reads the installed version.">*</span>
                                                @endunless
                                            </div>
                                            <p
                                                class="mt-0.5 text-xs {{ in_array($check['state'], ['end_of_life', 'ending_soon'], true) ? $state['color'] . ' font-medium' : 'text-fg-muted' }}">
                                                @if ($check['eol'])
                                                    {{ $check['state'] === 'end_of_life' ? 'Ended' : 'Supported until' }} {{ $check['eol']->format('j M Y') }}
                                                @elseif ($check['state'] === 'supported')
                                                    No end date yet
                                                @else
                                                    No end-of-life data for {{ $check['cycle'] ?? $check['version'] }}
                                                @endif
                                            </p>
                                        @else
                                            <p class="text-sm text-fg-subtle">Not checked yet</p>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($runtimes->contains(fn($runtime) => collect($runtime['checks'])->contains('detected', false)))
                <p class="mt-3 text-xs text-fg-subtle">* Configured version. The next audit reads what is installed.</p>
            @endif
        @endif
    </x-card>
</div>
