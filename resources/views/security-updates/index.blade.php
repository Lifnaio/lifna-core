<x-app-layout :title="$site->name . ' · Security'" :currentSite="$site">
    @php
        $severityTones = ['critical' => 'danger', 'high' => 'danger', 'medium' => 'warning', 'low' => 'neutral', 'unrated' => 'neutral'];
        $severityWords = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Moderate', 'low' => 'Low', 'unrated' => 'Unrated'];
        $alertTones = ['danger' => 'danger', 'warning' => 'warning', 'purple' => 'info', 'info' => 'info', 'success' => 'success', 'neutral' => 'neutral'];
        $shouldPoll = $auditPending || $openTasks->contains(fn($task) => $task->isInProgress());
        $canUpdate = auth()->user()?->can('update', $site) ?? false;
        $isFirstVisit = $openTasks->isEmpty() && $history->total() === 0 && $events->isEmpty();
        $severityMix = $findings
            ->groupBy(fn($row) => $row['finding']->normalisedSeverity())
            ->sortByDesc(fn($rows) => $rows->first()['finding']->severityRank())
            ->map(fn($rows, $severity) => $rows->count() . ' ' . strtolower($severityWords[$severity] ?? $severity))
            ->implode(' · ');
        $reviewTasks = $openTasks->filter(
            fn($task) => in_array($task->state, [\App\Enums\PilotTaskState::ReadyForReview, \App\Enums\PilotTaskState::NeedsReview], true),
        );
        $runningTasks = $openTasks->reject(fn($task) => $reviewTasks->contains($task));
        // Every step of a run is its own event; the history keeps audits, settings and where each run ended.
        $historyEvents = $events->reject(
            fn($event) => $event->type === 'task_state_changed' &&
                !in_array($event->status, ['ready_for_review', 'needs_review', 'resolved', 'cancelled', 'superseded', 'failed'], true),
        );
    @endphp

    <x-page-header title="Security" subtitle="Known vulnerabilities in this site's code, the fixes Lifna has prepared and what has been done so far."
        :breadcrumbs="[
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Security'],
        ]">
        <x-slot:actions>
            @if ($site->pilot_security_updates_enabled && $canUpdate && $status['key'] !== 'unknown')
                <form method="POST" action="{{ route('security-updates.check', $site->slug) }}">@csrf
                    @if ($auditPending)
                        <x-lifna::button variant="secondary" icon="lucide:loader-circle" type="submit" disabled
                            data-pilot-audit-pending>Auditing…</x-lifna::button>
                    @else
                        <x-lifna::button variant="secondary" icon="lucide:scan-search" type="submit">Run audit</x-lifna::button>
                    @endif
                </form>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div data-pilot-status="{{ $status['key'] }}"
        @if ($shouldPoll) data-poll-url="{{ route('security-updates.index', $site->slug) }}" data-poll-signature="{{ $pollSignature }}" @endif>
        @if ($status['key'] === 'unknown')
            <x-lifna::empty-state :level="2" icon="lucide:shield-check" title="No audit has run yet"
                description="The first audit runs tonight, then every night. You can also run one now." class="mb-6">
                @if ($canUpdate)
                    <x-slot:action>
                        <form method="POST" action="{{ route('security-updates.check', $site->slug) }}" data-pilot-first-audit>@csrf
                            <x-lifna::button icon="lucide:scan-search" type="submit">Run first audit</x-lifna::button>
                        </form>
                    </x-slot:action>
                @endif
            </x-lifna::empty-state>
        @elseif (!in_array($status['key'], ['secure', 'review', 'updating'], true))
            <x-lifna::alert :tone="$alertTones[$status['tone']] ?? 'neutral'" :title="$status['title']" :live="false" class="mb-6">
                {{ $status['detail'] }}
                @if ($status['task'] || ($canUpdate && $status['key'] === 'disabled'))
                    <x-slot:actions>
                        @if ($status['task'])
                            <x-lifna::button size="sm" variant="secondary" :href="route('security-updates.show', [$site->slug, $status['task']])">View run #{{ $status['task']->id }}</x-lifna::button>
                        @else
                            <form method="POST" action="{{ route('security-updates.settings', $site->slug) }}" data-pilot-enable>@csrf
                                <input type="hidden" name="pilot_security_updates_enabled" value="1">
                                <x-lifna::button size="sm" icon="lucide:power" type="submit">Turn on security updates</x-lifna::button>
                            </form>
                        @endif
                    </x-slot:actions>
                @endif
            </x-lifna::alert>
        @else
            <p class="sr-only">{{ $status['title'] }}</p>
        @endif
    </div>

    @php
        $securityStats = [
            [
                'label' => 'Outstanding vulnerabilities',
                'value' => (string) $summary['advisories'],
                'hint' => $severityMix !== '' ? $severityMix : 'found by the last audits',
            ],
            ['label' => 'Fixes waiting for you', 'value' => (string) $summary['waiting'], 'hint' => 'tested and ready to review'],
            ['label' => 'Updates in progress', 'value' => (string) $summary['running'], 'hint' => 'being prepared and tested'],
            [
                'label' => 'Last audit',
                'value' => $summary['audited'] ? $summary['audited']->diffForHumans() : 'Not yet',
                'hint' => $site->pilot_security_updates_enabled ? 'runs every night' : 'security updates are off',
            ],
        ];
    @endphp
    <x-lifna::stats class="mb-6" data-security-summary :items="$securityStats" />

    @if ($latestAudit || $findings->isNotEmpty())
        <section aria-labelledby="vuln-h" class="mb-8">
            <h2 id="vuln-h" class="mb-3 text-sm font-semibold text-fg">Outstanding vulnerabilities</h2>
            @if ($findings->isEmpty())
                <p class="rounded-card border border-line bg-surface p-4 text-fg-muted" data-no-findings>
                    No known vulnerabilities in Composer or JavaScript packages at the last audit.
                </p>
            @else
                <x-lifna::table caption="Outstanding vulnerabilities, most severe first" data-findings-table>
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Package</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Severity</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Fix</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Progress</th>
                            <th scope="col" class="px-4 py-2.5 font-medium"><span class="sr-only">Next step</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($findings as ['finding' => $finding, 'task' => $task])
                            @php
                                $severity = $finding->normalisedSeverity();
                                $needsYou =
                                    $task && in_array($task->state, [\App\Enums\PilotTaskState::ReadyForReview, \App\Enums\PilotTaskState::NeedsReview], true);
                                [$progressTone, $progressLabel] = match (true) {
                                    $task === null => [
                                        'neutral',
                                        $site->pilot_security_updates_enabled ? 'A fix starts after the next audit' : 'Security updates are off',
                                    ],
                                    $task->state === \App\Enums\PilotTaskState::NeedsReview => ['danger', 'Stopped, needs someone to look'],
                                    $task->state === \App\Enums\PilotTaskState::ReadyForReview => ['warning', 'Fix tested, waiting for your review'],
                                    default => ['running', 'Fix being prepared: ' . strtolower($task->state->label())],
                                };
                            @endphp
                            <tr class="max-sm:relative" data-finding="{{ $finding->id }}">
                                <td data-primary class="px-4 py-3">
                                    <span class="font-mono text-xs font-medium text-fg">{{ $finding->package }}@if ($finding->isJavaScript())
                                            <span class="font-sans font-normal text-fg-muted">(JavaScript)</span>
                                        @endif
                                    </span>
                                    <span class="mt-0.5 block text-xs text-fg-muted">
                                        @if ($finding->advisory_url)
                                            <x-lifna::link :href="$finding->advisory_url" :external="true" :subtle="true">{{ $finding->shortTitle() }}</x-lifna::link>
                                        @else
                                            {{ $finding->shortTitle() }}
                                        @endif
                                    </span>
                                </td>
                                <td data-label="Severity" class="px-4 py-3"><x-lifna::badge
                                        :tone="$severityTones[$severity] ?? 'neutral'">{{ $severityWords[$severity] ?? ucfirst($severity) }}</x-lifna::badge></td>
                                <td data-label="Fix" class="px-4 py-3 font-mono text-xs">
                                    <span>{{ $finding->installed_version }}@if ($finding->fixed_version)
                                            to {{ $finding->fixed_version }}@else<span class="font-sans text-sm text-fg-muted"> · none yet</span>
                                        @endif
                                    </span>
                                </td>
                                <td data-label="Progress" class="px-4 py-3">
                                    <span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot :tone="$progressTone"
                                            :label="$progressLabel" />{{ $progressLabel }}</span>
                                </td>
                                <td class="px-4 py-3 sm:text-right">
                                    @if ($task)
                                        <x-lifna::button size="sm" :variant="$needsYou ? 'primary' : 'ghost'"
                                            :href="route('security-updates.show', [$site->slug, $task])">{{ $needsYou ? 'Review' : 'View run' }}</x-lifna::button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            @endif
        </section>
    @endif

    @unless ($isFirstVisit)
        <section aria-labelledby="runs-h" class="mb-8">
            <h2 id="runs-h" class="mb-3 text-sm font-semibold text-fg">Update runs</h2>
            @if ($openTasks->isEmpty())
                <p class="rounded-card border border-line bg-surface p-4 text-fg-muted">No updates in progress. Lifna starts a run when an audit finds an advisory.
                </p>
            @endif
            <div class="space-y-3">
                @foreach ($reviewTasks as $task)
                    @php
                        $stages = $task->progress();
                        $doneCount = collect($stages)->where('status', 'done')->count();
                        $highest = $task->highestSeverity();
                        $testCopy = $task->environment?->status === 'active' && $task->environment->url ? $task->environment : null;
                        $reviewUrl = $task->pull_request_url ?: $task->githubCompareUrl();
                    @endphp
                    <div class="rounded-card border border-line bg-surface p-4" data-pilot-open-run="{{ $task->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-medium text-fg">{{ $task->packageSummary() }}
                                    @if ($highest)
                                        <x-lifna::badge :tone="$severityTones[$highest] ?? 'neutral'">{{ $severityWords[$highest] ?? ucfirst($highest) }}</x-lifna::badge>
                                    @endif
                                </p>
                                <p class="mt-1 text-fg-muted">
                                    Run #{{ $task->id }} · {{ $task->advisoryFindings()->count() }}
                                    {{ Str::plural('advisory', $task->advisoryFindings()->count()) }} · prepared {{ $task->created_at?->diffForHumans() }}.
                                    @if ($task->state === \App\Enums\PilotTaskState::NeedsReview && $task->needsReviewReason())
                                        {{ $task->needsReviewReason() }}
                                    @endif
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                @if ($reviewUrl)
                                    <x-lifna::button :icon="$task->pull_request_url ? 'lucide:git-pull-request' : 'lucide:git-compare'" :href="$reviewUrl" target="_blank"
                                        rel="noopener">{{ $task->pull_request_url ? 'Review pull request' : 'Compare changes' }}</x-lifna::button>
                                @endif
                                @if ($testCopy)
                                    <x-lifna::button variant="secondary" icon="lucide:external-link" :href="$testCopy->url" target="_blank" rel="noopener">Open the test
                                        copy</x-lifna::button>
                                @endif
                                <x-lifna::button variant="secondary" :href="route('security-updates.show', [$site->slug, $task])">View run #{{ $task->id }}</x-lifna::button>
                            </div>
                        </div>
                        <div class="mt-4 border-t border-line pt-4" data-pilot-progress>
                            <x-lifna::progress :label="$doneCount . ' of ' . count($stages) . ' steps done'" :value="$doneCount" :max="count($stages)" :showValue="false" class="mb-4" />
                            <x-lifna::timeline label="What Lifna did">
                                @foreach ($stages as $stage)
                                    <x-lifna::timeline-item :title="$stage['label']" :status="['done' => 'done', 'current' => 'current', 'stopped' => 'failed'][$stage['status']] ?? 'pending'" :time="$stage['at']?->diffForHumans()" :last="$loop->last" />
                                @endforeach
                            </x-lifna::timeline>
                        </div>
                        <x-pilot.run-actions class="mt-4 border-t border-line pt-4" :site="$site" :task="$task" />
                    </div>
                @endforeach
                @foreach ($runningTasks as $task)
                    @php
                        $stages = collect($task->progress());
                        $current = $stages->search(fn($stage) => in_array($stage['status'], ['current', 'stopped'], true));
                        $currentStage = $current === false ? null : $stages[$current];
                    @endphp
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-card border border-line bg-surface p-4"
                        data-pilot-open-run="{{ $task->id }}">
                        <div class="min-w-0">
                            <p class="font-medium text-fg">{{ $task->packageSummary() }}
                                @if ($task->highestSeverity())
                                    <x-lifna::badge
                                        :tone="$severityTones[$task->highestSeverity()] ?? 'neutral'">{{ $severityWords[$task->highestSeverity()] ?? ucfirst($task->highestSeverity()) }}</x-lifna::badge>
                                @endif
                            </p>
                            <p class="mt-1 flex items-center gap-1.5 text-fg-muted" data-pilot-progress>
                                <x-lifna::status-dot :tone="$task->isInProgress() ? 'running' : 'neutral'" :label="$task->state->label()" />
                                @if ($currentStage)
                                    Step {{ $current + 1 }} of {{ $stages->count() }}: {{ $currentStage['label'] }}.
                                @else
                                    {{ $task->state->label() }}.
                                @endif
                                Started {{ $task->created_at?->diffForHumans() }}.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <x-pilot.run-actions :site="$site" :task="$task" />
                            <x-lifna::button size="sm" variant="ghost" :href="route('security-updates.show', [$site->slug, $task])">View run #{{ $task->id }}</x-lifna::button>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endunless

    @if ($isFirstVisit)
        <section aria-labelledby="how-h" class="mb-8" data-pilot-how-it-works>
            <h2 id="how-h" class="mb-3 text-sm font-semibold text-fg">How Lifna keeps this site secure</h2>
            <ol class="grid gap-px overflow-hidden rounded-card border border-line bg-line sm:grid-cols-3">
                @foreach ([['Audit', 'Every night, and whenever you run an audit, Lifna checks composer.lock and any npm and Yarn lockfiles against published security advisories.'], ['Prepare and test', 'For each advisory Lifna updates the package on its own branch and tests it in a temporary copy of production.'], ['Review and deploy', 'Lifna opens a pull request and tells you when it is ready. Anything that needs a closer look waits for you.']] as [$stepTitle, $stepCopy])
                    <li class="bg-surface p-4">
                        <p class="font-medium text-fg">{{ $loop->iteration }}. {{ $stepTitle }}</p>
                        <p class="mt-1 text-fg-muted">{{ $stepCopy }}</p>
                    </li>
                @endforeach
            </ol>
        </section>
    @else
        <section aria-labelledby="hist-h" class="mb-8">
            <h2 id="hist-h" class="mb-3 text-sm font-semibold text-fg">Security history</h2>
            @if ($historyEvents->isEmpty())
                <p class="rounded-card border border-line bg-surface p-4 text-fg-muted">No security update activity yet.</p>
            @else
                <x-lifna::table caption="Audits, update runs and setting changes, newest first" data-security-history>
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">What happened</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Result</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Run</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($historyEvents as $event)
                            @php
                                $tone = match (true) {
                                    $event->type === 'audit_failed', in_array($event->status, ['failed', 'needs_review'], true) => 'danger',
                                    in_array($event->type, ['audit_completed', 'javascript_audit_completed'], true) && $event->status === 'secure' => 'success',
                                    in_array($event->type, ['audit_completed', 'javascript_audit_completed', 'advisory_detected'], true) => 'warning',
                                    in_array($event->status, ['ready_for_review', 'resolved'], true) => 'success',
                                    in_array($event->type, ['audit_queued', 'audit_started'], true) => 'running',
                                    default => 'neutral',
                                };
                                $result = $event->status ? str($event->status)->replace('_', ' ')->ucfirst()->toString() : 'Recorded';
                                $firstLine = trim(strtok($event->message, "\n") ?: $event->message);
                                $headline = Str::limit($firstLine, 120);
                                $reason = is_array($event->metadata) && is_string($event->metadata['reason'] ?? null) ? $event->metadata['reason'] : null;
                                $details = $headline !== trim($event->message) ? $event->message : $reason;
                            @endphp
                            <tr data-pilot-event="{{ $event->type }}">
                                <td data-primary class="px-4 py-3 text-fg">
                                    <span class="break-words">{{ $headline }}</span>
                                    @if ($details)
                                        <details class="group mt-1">
                                            <summary class="cursor-pointer list-none text-xs font-medium text-accent-fg [&::-webkit-details-marker]:hidden">
                                                <span class="group-open:hidden">Show details</span><span class="hidden group-open:inline">Hide details</span>
                                            </summary>
                                            <x-lifna::log-viewer :log="(string) $details" source="Details" filename="security-run.log" max-height="max-h-64"
                                                :expandable="false" class="mt-2" />
                                        </details>
                                    @endif
                                </td>
                                <td data-label="Result" class="px-4 py-3"><span class="flex items-center gap-1.5 text-fg-muted"><x-lifna::status-dot
                                            :tone="$tone" :label="$result" />{{ $result }}</span></td>
                                <td data-label="When" class="whitespace-nowrap px-4 py-3 text-fg-muted">{{ $event->created_at->diffForHumans() }}</td>
                                <td data-label="Run" class="px-4 py-3">
                                    @if ($event->pilot_task_id)
                                        <x-lifna::link :href="route('security-updates.show', [$site->slug, $event->pilot_task_id])">#{{ $event->pilot_task_id }}</x-lifna::link>
                                    @else
                                        <span class="text-fg-muted">None</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
            @endif
        </section>

        @if ($history->total() > 0)
            <section aria-labelledby="done-h" class="mb-8" id="history" data-pilot-history>
                <h2 id="done-h" class="mb-3 text-sm font-semibold text-fg">Finished update runs</h2>
                <x-lifna::table caption="{{ $history->total() . ' merged, cancelled or superseded ' . Str::plural('run', $history->total()) }}">
                    <thead class="border-b border-line text-left text-xs text-fg-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 font-medium">Update</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">Result</th>
                            <th scope="col" class="px-4 py-2.5 font-medium">When</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($history as $task)
                            <tr>
                                <td data-primary class="px-4 py-3">
                                    <a class="font-medium text-fg hover:underline"
                                        href="{{ route('security-updates.show', [$site->slug, $task]) }}">{{ $task->packageSummary() }}</a>
                                    <span class="mt-0.5 block text-xs text-fg-muted">Run #{{ $task->id }} · {{ $task->advisoryFindings()->count() }}
                                        {{ Str::plural('advisory', $task->advisoryFindings()->count()) }}</span>
                                </td>
                                <td data-label="Result" class="px-4 py-3"><x-lifna::badge :tone="$task->state->tone()">{{ $task->state->label() }}</x-lifna::badge>
                                </td>
                                <td data-label="When" class="px-4 py-3 text-fg-muted">{{ $task->updated_at?->format('j M Y') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-lifna::table>
                @if ($history->hasPages())
                    <div class="mt-3">{{ $history->fragment('history')->links() }}</div>
                @endif
            </section>
        @endif
    @endif

    @include('security-updates._dependency-checks')

    @if ($canUpdate)
        <p class="mt-6 text-fg-muted">Security updates are part of Lifna Cloud and need nothing else. <x-lifna::link :href="route('sites.settings', $site->slug) . '#security-updates'">Change how updates are
                handled</x-lifna::link></p>
    @endif

    @if ($shouldPoll)
        <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
            (() => {
                const status = document.querySelector('[data-pilot-status][data-poll-url]');
                if (!status) return;
                const poll = async () => {
                    try {
                        const response = await fetch(status.dataset.pollUrl, {
                            headers: {
                                Accept: 'application/json'
                            },
                            cache: 'no-store'
                        });
                        if (response.ok) {
                            const data = await response.json();
                            if (data.signature !== status.dataset.pollSignature) {
                                window.location.reload();
                                return;
                            }
                        }
                    } catch (error) {}
                    window.lifnaWhenAwake(poll, 8000);
                };
                window.lifnaWhenAwake(poll, 8000);
            })();
        </script>
    @endif
</x-app-layout>
