<x-app-layout :title="$site->name . ' · Security'" :currentSite="$site">
    @php
        $statusStyles = [
            'success' => [
                'box' => 'border-success-line bg-success-soft',
                'icon' => 'bg-success-soft text-success-fg',
                'title' => 'text-success-fg',
                'text' => 'text-success-fg',
            ],
            'danger' => [
                'box' => 'border-danger-line bg-danger-soft',
                'icon' => 'bg-danger-soft text-danger-fg',
                'title' => 'text-danger-fg',
                'text' => 'text-danger-fg',
            ],
            'warning' => [
                'box' => 'border-warning-line bg-warning-soft',
                'icon' => 'bg-warning-soft text-warning-fg',
                'title' => 'text-warning-fg',
                'text' => 'text-warning-fg',
            ],
            'info' => [
                'box' => 'border-accent-line bg-accent-soft',
                'icon' => 'bg-accent-soft text-accent-fg',
                'title' => 'text-accent-fg',
                'text' => 'text-accent-fg',
            ],
            'purple' => [
                'box' => 'border-accent-line bg-accent-soft',
                'icon' => 'bg-accent-soft text-accent-fg',
                'title' => 'text-accent-fg',
                'text' => 'text-accent-fg',
            ],
            'neutral' => [
                'box' => 'border-line bg-surface',
                'icon' => 'bg-subtle text-fg-muted',
                'title' => 'text-fg',
                'text' => 'text-fg-muted',
            ],
        ];
        $style = $statusStyles[$status['tone']] ?? $statusStyles['neutral'];
        $shortStageLabels = ['queued' => 'Queued', 'branch' => 'Branch', 'preview' => 'Update', 'validation' => 'Validate', 'ci' => 'CI', 'done' => 'Review'];
        $severityTones = ['critical' => 'danger', 'high' => 'danger', 'medium' => 'warning', 'low' => 'info', 'unrated' => 'neutral'];
        $shouldPoll = $auditPending || $openTasks->contains(fn($task) => $task->isInProgress());
        $canUpdate = auth()->user()?->can('update', $site) ?? false;
        $isFirstVisit = $openTasks->isEmpty() && $history->total() === 0 && $events->isEmpty();
    @endphp

    <x-page-header title="Security" icon="lucide:shield-check" :breadcrumbs="[
        ['label' => 'Sites', 'url' => route('sites.index')],
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Security'],
    ]">
        <x-slot:meta>Lifna checks {{ $site->name }}'s Composer and JavaScript packages for known vulnerabilities, prepares tested updates for you, and
            tracks when PHP, Drupal, the database and Node.js reach end of life.</x-slot:meta>
        <x-slot:actions>
            @if ($site->pilot_security_updates_enabled && $canUpdate && $status['key'] !== 'unknown')
                <form method="POST" action="{{ route('security-updates.check', $site->slug) }}">@csrf
                    @if ($auditPending)
                        <x-button variant="secondary" icon="lucide:loader-circle" disabled data-pilot-audit-pending>Auditing…</x-button>
                    @else
                        <x-button variant="secondary" icon="lucide:scan-line">Run audit</x-button>
                    @endif
                </form>
            @endif
        </x-slot:actions>
    </x-page-header>

    <section class="mb-6 flex flex-wrap items-start gap-4 rounded-xl border p-5 {{ $style['box'] }}" data-pilot-status="{{ $status['key'] }}"
        @if ($shouldPoll) data-poll-url="{{ route('security-updates.index', $site->slug) }}" data-poll-signature="{{ $pollSignature }}" @endif>
        <span class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg {{ $style['icon'] }}">
            <iconify-icon class="text-xl {{ in_array($status['key'], ['updating', 'auditing'], true) ? 'animate-spin' : '' }}"
                icon="{{ $status['key'] === 'auditing' ? 'lucide:loader-circle' : $status['icon'] }}"></iconify-icon>
        </span>
        <div class="min-w-0 flex-1 basis-64">
            <p class="text-base font-semibold {{ $style['title'] }}">{{ $status['title'] }}</p>
            <p class="mt-0.5 text-sm {{ $style['text'] }}">{{ $status['detail'] }}</p>
            @if ($latestAudit)
                <p class="mt-2 text-xs {{ $style['text'] }} opacity-80">
                    Last audit {{ $latestAudit->completed_at?->diffForHumans() }}:
                    @if ($latestAudit->status === 'failed')
                        failed.
                    @elseif ($latestAudit->status === 'secure')
                        no advisories.
                    @else
                        {{ $latestAudit->advisoryCount() }} {{ Str::plural('advisory', $latestAudit->advisoryCount()) }} found.
                    @endif
                    @if ($site->pilot_security_updates_enabled)
                        Lifna also checks nightly.
                    @endif
                </p>
            @endif
        </div>
        @if ($status['task'])
            <x-button class="flex-shrink-0" variant="secondary" size="sm" :href="route('security-updates.show', [$site->slug, $status['task']])" iconRight="lucide:arrow-right">
                View run #{{ $status['task']->id }}
            </x-button>
        @elseif ($canUpdate && $status['key'] === 'unknown')
            <form class="flex-shrink-0" method="POST" action="{{ route('security-updates.check', $site->slug) }}" data-pilot-first-audit>@csrf
                <x-button variant="primary" icon="lucide:scan-line">Run first audit</x-button>
            </form>
        @elseif ($canUpdate && $status['key'] === 'disabled')
            <form class="flex-shrink-0" method="POST" action="{{ route('security-updates.settings', $site->slug) }}" data-pilot-enable>@csrf
                <input type="hidden" name="pilot_security_updates_enabled" value="1">
                <x-button variant="primary" icon="lucide:power">Turn on security updates</x-button>
            </form>
        @endif
    </section>

    <dl class="mb-6 grid grid-cols-2 divide-x divide-y divide-line overflow-hidden rounded-card border border-line bg-surface shadow-surface lg:grid-cols-4 lg:divide-y-0"
        data-security-summary>
        @foreach ([['Outstanding advisories', $summary['advisories'], 'found by the last audits'], ['Fixes waiting for you', $summary['waiting'], 'update runs to review'], ['Updates in progress', $summary['running'], 'being prepared and tested'], ['Last audit', $summary['audited'] ? $summary['audited']->diffForHumans() : 'Not yet', $site->pilot_security_updates_enabled ? 'runs every night' : 'security updates are off']] as [$label, $value, $hint])
            <div class="min-w-0 p-4">
                <dt class="text-xs text-fg-muted">{{ $label }}</dt>
                <dd class="mt-1 break-words text-xl font-semibold tabular-nums text-fg">{{ $value }}</dd>
                <dd class="mt-0.5 text-xs text-fg-muted">{{ $hint }}</dd>
            </div>
        @endforeach
    </dl>

    @if ($isFirstVisit)
        <x-card title="How Lifna keeps this site secure" :subtitle="$site->pilot_security_updates_enabled
            ? 'Nothing to review yet. Here is what happens once Lifna finds an advisory.'
            : 'Here is what Lifna does once you turn it on.'" data-pilot-how-it-works>
            <ol class="grid gap-4 sm:grid-cols-3">
                @foreach ([['lucide:scan-line', 'Audit', 'Every night, and whenever you run an audit, Lifna checks composer.lock and any npm and Yarn lockfiles against published security advisories.'], ['lucide:git-branch', 'Prepare and test', 'For each advisory Lifna updates the package on its own branch and tests it in a temporary copy of production.'], ['lucide:git-pull-request', 'Review and deploy', 'Lifna opens a pull request and tells you when it is ready. Anything that needs a closer look waits for you.']] as [$stepIcon, $stepTitle, $stepCopy])
                    <li class="flex gap-3 rounded-lg bg-subtle p-4">
                        <span class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-fg">
                            <iconify-icon class="text-base" icon="{{ $stepIcon }}"></iconify-icon>
                        </span>
                        <div class="min-w-0">
                            <p class="text-sm font-semibold text-fg">{{ $loop->iteration }}. {{ $stepTitle }}</p>
                            <p class="mt-1 text-sm text-fg-muted">{{ $stepCopy }}</p>
                        </div>
                    </li>
                @endforeach
            </ol>
            @if ($canUpdate)
                <p class="mt-4 text-xs text-fg-muted">
                    Change this in <a class="font-medium text-accent-fg hover:text-accent-fg"
                        href="{{ route('sites.settings', $site->slug) }}#security-updates">site settings</a>.
                </p>
            @endif
        </x-card>
    @else
        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr),360px]">
            <div class="min-w-0 space-y-5">
                <x-card title="Update runs" subtitle="Each run fixes one or more advisories on its own branch, tested before you see it.">
                    @if ($openTasks->isEmpty())
                        <div class="flex items-center gap-3 rounded-lg bg-subtle p-4 text-sm text-fg-muted">
                            <iconify-icon class="text-lg text-fg-subtle" icon="lucide:inbox"></iconify-icon>
                            No updates in progress. Lifna starts a run when an audit finds an advisory.
                        </div>
                    @else
                        <div class="space-y-4">
                            @foreach ($openTasks as $task)
                                @php
                                    $latestTaskEvent = $task->events->sortByDesc('id')->first();
                                    $findingCount = $task->advisoryFindings()->count();
                                @endphp
                                <div class="overflow-hidden rounded-xl border border-accent-line bg-surface shadow-sm transition-colors hover:border-accent-line"
                                    data-pilot-open-run="{{ $task->id }}">
                                    <a class="block p-4 hover:bg-accent-soft/40" href="{{ route('security-updates.show', [$site->slug, $task]) }}">
                                        <div class="flex items-start justify-between gap-3">
                                            <div class="min-w-0">
                                                <p class="truncate font-semibold text-fg"
                                                    title="{{ $task->advisoryFindings()->pluck('package')->unique()->implode(', ') }}">
                                                    {{ $task->packageSummary() }}</p>
                                                <div class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-fg-muted">
                                                    <span>Run #{{ $task->id }} · {{ $findingCount }} {{ Str::plural('advisory', $findingCount) }} ·
                                                        started
                                                        {{ $task->created_at?->diffForHumans() }}</span>
                                                    @foreach ($task->severityCounts() as $severity => $count)
                                                        <x-badge class="!px-2 !py-0.5" :tone="$severityTones[$severity]">{{ $count }} {{ $severity }}</x-badge>
                                                    @endforeach
                                                </div>
                                            </div>
                                            <x-badge class="flex-shrink-0 whitespace-nowrap" :tone="$task->state->tone()"
                                                :pulse="$task->isInProgress()">{{ $task->state->label() }}</x-badge>
                                        </div>
                                        <ol class="mt-4 grid grid-cols-3 gap-x-2 gap-y-2 sm:grid-cols-6">
                                            @foreach ($task->progress() as $stage)
                                                <li class="flex min-w-0 items-center gap-1.5 text-xs">
                                                    <x-pilot.stage-icon class="flex-shrink-0 text-base" :status="$stage['status']" />
                                                    <span
                                                        class="truncate {{ $stage['status'] === 'pending' ? 'text-fg-subtle' : 'font-medium text-fg-muted' }}"
                                                        title="{{ $stage['label'] }}">{{ $task->state === \App\Enums\PilotTaskState::Resolved && $stage['key'] === 'done' ? 'Merged' : $shortStageLabels[$stage['key']] ?? $stage['label'] }}</span>
                                                </li>
                                            @endforeach
                                        </ol>
                                        @if ($latestTaskEvent)
                                            <p class="mt-3 truncate rounded-lg bg-subtle px-3 py-2 text-xs text-fg-muted">
                                                <span class="text-fg-subtle">{{ $latestTaskEvent->created_at?->diffForHumans() }} ·</span>
                                                {{ Str::limit(strtok($latestTaskEvent->message, "\n") ?: $latestTaskEvent->message, 160) }}
                                            </p>
                                        @endif
                                    </a>
                                    <x-pilot.run-actions class="border-t border-accent-line bg-subtle/60 px-4 py-2" :site="$site" :task="$task" />
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-card>

                @if ($history->total() > 0)
                    <details class="group overflow-hidden rounded-xl border border-line bg-surface shadow-sm shadow-slate-200/50" data-pilot-history
                        @if (request()->has('history')) open @endif>
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-4 [&::-webkit-details-marker]:hidden">
                            <div>
                                <h3 class="text-base font-semibold text-fg">Run history</h3>
                                <p class="mt-0.5 text-sm text-fg-muted">
                                    {{ $history->total() . ' merged, cancelled or superseded ' . Str::plural('run', $history->total()) }}</p>
                            </div>
                            <iconify-icon class="text-lg text-fg-subtle transition-transform group-open:rotate-180" icon="lucide:chevron-down"></iconify-icon>
                        </summary>
                        <div class="divide-y divide-line border-t border-line px-5">
                            @foreach ($history as $task)
                                @php
                                    $findingCount = $task->advisoryFindings()->count();
                                @endphp
                                <a class="flex items-center justify-between gap-3 py-3 text-sm hover:bg-subtle/60"
                                    href="{{ route('security-updates.show', [$site->slug, $task]) }}">
                                    <div class="min-w-0">
                                        <p class="truncate font-medium text-fg-muted"
                                            title="{{ $task->advisoryFindings()->pluck('package')->unique()->implode(', ') }}">
                                            {{ $task->packageSummary() }}</p>
                                        <p class="text-xs text-fg-subtle">Run #{{ $task->id }} · {{ $findingCount }}
                                            {{ Str::plural('advisory', $findingCount) }} ·
                                            {{ $task->updated_at?->format('j M Y') }}</p>
                                    </div>
                                    <x-badge :tone="$task->state->tone()">{{ $task->state->label() }}</x-badge>
                                </a>
                            @endforeach
                        </div>
                        @if ($history->hasPages())
                            <div class="border-t border-line px-5 py-3">{{ $history->fragment('history')->links() }}</div>
                        @endif
                    </details>
                @endif
            </div>

            <aside class="min-w-0">
                <x-card title="Activity" subtitle="Audits, runs and setting changes.">
                    <ol class="space-y-4">
                        @forelse ($events as $event)
                            @php
                                [$eventIcon, $eventColor] = match (true) {
                                    $event->type === 'audit_failed', in_array($event->status, ['failed', 'needs_review'], true) => [
                                        'lucide:circle-alert',
                                        'text-danger',
                                    ],
                                    in_array($event->type, ['audit_completed', 'javascript_audit_completed'], true) && $event->status === 'secure' => [
                                        'lucide:shield-check',
                                        'text-success-fg',
                                    ],
                                    in_array($event->type, ['audit_completed', 'javascript_audit_completed', 'advisory_detected'], true) => [
                                        'lucide:shield-alert',
                                        'text-warning',
                                    ],
                                    in_array($event->type, ['audit_queued', 'audit_started'], true) => ['lucide:scan-line', 'text-fg-subtle'],
                                    $event->type === 'advisories_already_covered' => ['lucide:link', 'text-accent'],
                                    $event->status === 'ready_for_review' => ['lucide:circle-check', 'text-success-fg'],
                                    in_array($event->status, ['cancelled', 'superseded'], true) => ['lucide:circle-slash', 'text-fg-subtle'],
                                    $event->type === 'task_state_changed' => ['lucide:git-branch', 'text-accent'],
                                    default => ['lucide:activity', 'text-fg-subtle'],
                                };
                                $firstLine = trim(strtok($event->message, "\n") ?: $event->message);
                                $headline = Str::limit($firstLine, 120);
                                $reason = is_array($event->metadata) && is_string($event->metadata['reason'] ?? null) ? $event->metadata['reason'] : null;
                                $details = $headline !== trim($event->message) ? $event->message : $reason;
                            @endphp
                            <li class="flex gap-3" data-pilot-event="{{ $event->type }}">
                                <iconify-icon class="mt-0.5 flex-shrink-0 text-base {{ $eventColor }}" icon="{{ $eventIcon }}"></iconify-icon>
                                <div class="min-w-0 flex-1">
                                    <p class="break-words text-sm font-medium text-fg">{{ $headline }}</p>
                                    @if ($details)
                                        <details class="group mt-1">
                                            <summary
                                                class="cursor-pointer list-none text-xs font-medium text-accent-fg hover:text-accent-fg [&::-webkit-details-marker]:hidden">
                                                <span class="group-open:hidden">Show details</span><span class="hidden group-open:inline">Hide details</span>
                                            </summary>
                                            <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-words rounded-lg bg-slate-950 p-3 text-[11px] leading-4 text-slate-100">{{ $details }}</pre>
                                        </details>
                                    @endif
                                    <p class="mt-1 text-xs text-fg-subtle">
                                        {{ $event->created_at->diffForHumans() }}
                                        @if ($event->pilot_task_id)
                                            · <a class="font-medium text-accent-fg hover:text-accent-fg"
                                                href="{{ route('security-updates.show', [$site->slug, $event->pilot_task_id]) }}">Run
                                                #{{ $event->pilot_task_id }}</a>
                                        @endif
                                    </p>
                                </div>
                            </li>
                        @empty
                            <p class="text-sm text-fg-muted">No security update activity yet.</p>
                        @endforelse
                    </ol>
                </x-card>
            </aside>
        </div>
    @endif

    @include('security-updates._dependency-checks')

    @if ($shouldPoll)
        <script>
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
                    setTimeout(poll, 8000);
                };
                setTimeout(poll, 8000);
            })();
        </script>
    @endif
</x-app-layout>
