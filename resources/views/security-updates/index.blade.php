<x-app-layout :title="$site->name . ' · Security'" :currentSite="$site">
    @php
        $severityTones = ['critical' => 'danger', 'high' => 'danger', 'medium' => 'warning', 'low' => 'neutral', 'unrated' => 'neutral'];
        $severityWords = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Moderate', 'low' => 'Low', 'unrated' => 'Unrated'];
        $alertTones = ['danger' => 'danger', 'warning' => 'warning', 'purple' => 'info', 'info' => 'info', 'success' => 'success', 'neutral' => 'neutral'];
        $shouldPoll = $auditPending || $openTasks->contains(fn($task) => $task->isInProgress());
        $canUpdate = auth()->user()?->can('update', $site) ?? false;
        $isFirstVisit = $openTasks->isEmpty() && $history->total() === 0 && $events->isEmpty();
        $reviewTasks = $openTasks->filter(fn($task) => $task->state->awaitsPerson());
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
            @if ($canUpdate)
                <x-lifna::button variant="ghost" icon="lucide:sliders-horizontal" :href="route('sites.settings', $site->slug) . '#security-updates'">Update settings</x-lifna::button>
            @endif
            @if ($site->pilot_security_updates_enabled && $canUpdate && $status['key'] !== 'unknown')
                <form method="POST" action="{{ route('security-updates.check', $site->slug) }}">@csrf
                    @if ($auditPending)
                        <x-lifna::button variant="secondary" icon="lucide:loader-circle" type="submit" disabled
                            data-pilot-audit-pending>Scanning…</x-lifna::button>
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
                @if ($status['key'] === 'awaiting_deploy')
                    <x-slot:actions>
                        <x-lifna::button size="sm" variant="secondary" :href="route('deployments.index', array_filter([$site->slug, 'env' => $site->productionEnvironment?->slug]))">Go to deployments</x-lifna::button>
                    </x-slot:actions>
                @elseif ($status['task'] || ($canUpdate && $status['key'] === 'disabled'))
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
                'hint' => $packages === [] ? 'found by the last audits' : 'in ' . count($packages) . ' ' . Str::plural('package', count($packages)),
            ],
            [
                'label' => 'Needs action from you',
                'value' => (string) ($summary['ready'] + $summary['blocked']),
                'hint' => match (true) {
                    $summary['ready'] > 0 && $summary['blocked'] > 0 => $summary['ready'] . ' ready for review, ' . $summary['blocked'] . ' blocked',
                    $summary['ready'] > 0 => 'tested and ready for review',
                    $summary['blocked'] > 0 => 'blocked, see why below',
                    default => 'nothing to review',
                },
            ],
            [
                'label' => 'Updates in progress',
                'value' => (string) $summary['running'],
                'hint' => $summary['running'] > 0 ? 'Lifna is working on ' . ($summary['running'] === 1 ? 'it' : 'them') . ', nothing to do' : 'none running',
            ],
            [
                'label' => 'Last audit',
                'value' => $summary['audited'] ? $summary['audited']->diffForHumans() : 'Not yet',
                'hint' => $site->pilot_security_updates_enabled ? 'runs every night' : 'security updates are off',
            ],
        ];
    @endphp
    <x-lifna::stats class="mb-8" data-security-summary :items="$securityStats" />

    @unless ($isFirstVisit)
        <section aria-labelledby="runs-h" class="mb-8">
            <h2 id="runs-h" class="mb-3 text-sm font-semibold text-fg">Update runs</h2>
            @if ($openTasks->isEmpty())
                <p class="rounded-card border border-line bg-surface p-4 text-fg-muted">No updates in progress. Lifna starts a run when an audit finds an advisory.
                </p>
            @else
                <ul class="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface">
                    {{-- What waits for a person comes first. --}}
                    @foreach ($reviewTasks->concat($runningTasks) as $task)
                        @php
                            $needsYou = $reviewTasks->contains($task);
                            $reviewUrl =
                                $task->state === \App\Enums\PilotTaskState::ReadyForReview ? ($task->pull_request_url ?: $task->githubCompareUrl()) : null;
                            $stages = collect($task->progress());
                            $at = $stages->search(fn($stage) => in_array($stage['status'], ['current', 'stopped'], true));
                            $step = $at === false ? null : 'Step ' . ($at + 1) . ' of ' . $stages->count() . ': ' . lcfirst($stages[$at]['label']);
                            [$tone, $words] = match ($task->state) {
                                \App\Enums\PilotTaskState::ReadyForReview => ['success', 'Ready for review: tested, checks passed'],
                                \App\Enums\PilotTaskState::NeedsReview => ['danger', 'Blocked: Lifna stopped and needs you to look at it'],
                                \App\Enums\PilotTaskState::Failed => ['warning', 'Failed: Lifna will try again by itself'],
                                default => ['running', $task->state->label() . ($step ? ' · ' . lcfirst($step) : '')],
                            };
                            $count = $task->advisoryFindings()->count();
                        @endphp
                        <li class="flex flex-wrap items-center justify-between gap-3 p-4" data-pilot-open-run="{{ $task->id }}">
                            <div class="min-w-0 flex-1 basis-72">
                                <p class="break-words font-medium text-fg">{{ $task->packageSummary() }}</p>
                                <p class="mt-1 flex items-start gap-2 text-fg-muted" data-pilot-progress>
                                    <x-lifna::status-dot class="mt-1.5" :tone="$tone" :label="$task->state->label()" />
                                    <span class="min-w-0">{{ $words }}</span>
                                </p>
                                @if ($task->state === \App\Enums\PilotTaskState::NeedsReview && $task->needsReviewReason())
                                    <p class="mt-1 line-clamp-2 break-words text-xs text-fg-muted">{{ $task->needsReviewReason() }}</p>
                                @endif
                                <p class="mt-1 text-xs text-fg-muted">Fixes {{ $count . ' ' . Str::plural('vulnerability', $count) }} · started
                                    {{ $task->created_at?->diffForHumans() }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-pilot.run-actions :site="$site" :task="$task" rerunVariant="secondary" />
                                <x-lifna::button size="sm" :variant="$reviewUrl === null && $needsYou ? 'primary' : 'secondary'" :href="route('security-updates.show', [$site->slug, $task])">{{ 'View run #' . $task->id }}</x-lifna::button>
                                @if ($reviewUrl)
                                    <x-lifna::button size="sm" :href="$reviewUrl" :icon="$task->pull_request_url ? 'lucide:git-pull-request' : 'lucide:git-compare'" target="_blank"
                                        rel="noopener">{{ $task->pull_request_url ? 'Review pull request' : 'Compare changes' }}</x-lifna::button>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endunless

    @if ($latestAudit || $findings->isNotEmpty())
        @php
            $tasksByFinding = $findings->mapWithKeys(fn($row) => [$row['finding']->id => $row['task']]);
            $deploying = $findings->contains(fn($row) => $row['finding']->awaitsDeploy()) && app(\App\Services\PilotSecurityStatus::class)->deploying($site);
            $packageStatus = function (array $row) use ($tasksByFinding, $site, $deploying): array {
                $task = $tasksByFinding[$row['findings']->first()->id] ?? null;
                if ($task === null) {
                    return match (true) {
                        $row['findings']->first()->awaitsDeploy() && $deploying => ['running', 'Deployment in progress', null],
                        $row['findings']->first()->awaitsDeploy() => [
                            'warning',
                            'Approved, fixed on ' . ($site->git_default_branch ?: 'main') . ', not deployed yet',
                            null,
                        ],
                        !$site->pilot_security_updates_enabled => ['neutral', 'Security updates are off', null],
                        $row['fixed'] === null => ['neutral', 'Waiting for a fix to be published', null],
                        default => ['neutral', 'A fix starts after the next audit', null],
                    };
                }
                [$tone, $words] = match ($task->state) {
                    \App\Enums\PilotTaskState::NeedsReview => ['danger', 'Blocked'],
                    \App\Enums\PilotTaskState::ReadyForReview => ['warning', 'Ready for review'],
                    \App\Enums\PilotTaskState::Failed => ['warning', 'Failed, trying again'],
                    default => ['running', $task->state->label()],
                };

                return [$tone, $words . ' in run #' . $task->id, route('security-updates.show', [$site->slug, $task])];
            };
        @endphp
        <section aria-labelledby="vuln-h" class="mb-8">
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <h2 id="vuln-h" class="text-sm font-semibold text-fg">Packages to update</h2>
                @if ($severityMix !== '')
                    <p class="text-xs text-fg-muted">{{ $severityMix }}</p>
                @endif
            </div>
            @if ($packages === [])
                <p class="rounded-card border border-line bg-surface p-4 text-fg-muted" data-no-findings>
                    No known vulnerabilities in Composer or JavaScript packages at the last audit.
                </p>
            @else
                <x-security.packages :rows="$packages" :status="$packageStatus" caption="Packages with known vulnerabilities, most severe first"
                    data-findings-table />
            @endif
        </section>
    @endif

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
    @endif

    <div class="space-y-3">
        @include('security-updates._dependency-checks')

        @unless ($isFirstVisit)
            <x-lifna::disclosure title="Security history" :level="2" :summary="$historyEvents->isEmpty() ? 'Nothing yet' : 'Last activity ' . $historyEvents->first()->created_at->diffForHumans()">
                @if ($historyEvents->isEmpty())
                    <p class="p-4 text-fg-muted">No security update activity yet.</p>
                @else
                    <x-lifna::table caption="Audits, update runs and setting changes, newest first" class="!rounded-none !border-0 !shadow-none"
                        data-security-history>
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
                                        in_array($event->type, ['audit_completed', 'javascript_audit_completed'], true) && $event->status === 'secure'
                                            => 'success',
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
            </x-lifna::disclosure>

            @if ($history->total() > 0)
                <x-lifna::disclosure title="Finished update runs" :level="2" id="history" :open="request()->has('history')" data-pilot-history :summary="$history->total() . ' resolved, cancelled or superseded ' . Str::plural('run', $history->total())">
                    <x-lifna::table caption="Finished update runs, newest first" class="!rounded-none !border-0 !shadow-none">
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
                        <div class="border-t border-line p-4">{{ $history->fragment('history')->links() }}</div>
                    @endif
                </x-lifna::disclosure>
            @endif
        @endunless
    </div>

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
