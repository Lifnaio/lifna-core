<x-app-layout :title="'Security update run · ' . $site->name" :currentSite="$site">
    @php
        $findings = $task->advisoryFindings();
        $packages = $findings
            ->sortByDesc(fn($finding) => $finding->severityRank())
            ->groupBy('package')
            ->sortByDesc(fn($group) => $group->max(fn($finding) => $finding->severityRank()));
        $codeChanges = $task->validations->firstWhere('type', 'code_changes');
        $configChanges = $task->validations->firstWhere('type', 'config_changes');
        $checks = $task->validations->reject(fn($validation) => in_array($validation->type, ['code_changes', 'config_changes'], true));
        $failedChecks = $checks->whereIn('status', ['failed', 'error'])->count();
        $reviewChecks = $checks->where('status', 'needs_review')->count();
        $githubReviewUrl = $task->pull_request_url ?: $task->githubCompareUrl();
        $latestEvent = $task->events->sortByDesc('id')->first();
        $progress = $task->progress();
        $activeStage = collect($progress)->first(fn($stage) => in_array($stage['status'], ['current', 'stopped'], true));
        $severityTones = ['critical' => 'danger', 'high' => 'danger', 'medium' => 'warning', 'low' => 'info', 'unrated' => 'neutral'];
        $stateTone = match ($task->state) {
            \App\Enums\PilotTaskState::ReadyForReview, \App\Enums\PilotTaskState::Resolved => 'success',
            \App\Enums\PilotTaskState::Failed, \App\Enums\PilotTaskState::NeedsReview => 'warning',
            \App\Enums\PilotTaskState::Cancelled, \App\Enums\PilotTaskState::Superseded => 'neutral',
            default => 'purple',
        };
        $statusPill = fn(?string $status) => match ($status) {
            'passed' => 'bg-emerald-100 text-emerald-800',
            'needs_review' => 'bg-amber-100 text-amber-900',
            'failed', 'error' => 'bg-rose-100 text-rose-800',
            default => 'bg-slate-100 text-slate-700',
        };
    @endphp
    <x-page-header :title="'Security update run #' . $task->id" icon="lucide:shield-check" :breadcrumbs="[
        ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
        ['label' => 'Security', 'url' => route('security-updates.index', $site->slug)],
        ['label' => 'Run #' . $task->id],
    ]" />
    <div class="space-y-4">
        @if ($majorUpgrades = $task->majorUpgrades())
            <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900" data-major-upgrade>
                <div class="flex items-center gap-2 font-semibold">
                    <iconify-icon icon="lucide:triangle-alert"></iconify-icon> Major version upgrade: review carefully
                </div>
                <p class="mt-1">Only a new major version fixes this advisory, so Lifna changed composer.json and upgraded:</p>
                <ul class="mt-2 list-disc pl-5">
                    @foreach ($majorUpgrades as $upgrade)
                        <li>{{ $upgrade }}</li>
                    @endforeach
                </ul>
                <p class="mt-2">Check the package's upgrade notes and test the features that use it. Lifna will not merge this automatically.</p>
            </div>
        @endif

        <x-card padding="p-5" data-pilot-summary>
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="min-w-0 space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-badge :tone="$stateTone">{{ str($task->state->value)->headline() }}</x-badge>
                        <span class="truncate font-mono text-sm font-semibold text-slate-900">{{ $task->packageSummary() }}</span>
                    </div>
                    @if ($findings->isNotEmpty())
                        <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
                            @foreach ($task->severityCounts() as $severity => $count)
                                <x-badge class="!px-2 !py-0.5" :tone="$severityTones[$severity] ?? 'neutral'">{{ $count }} {{ $severity }}</x-badge>
                            @endforeach
                            <span>{{ $findings->count() . ' ' . str('advisory')->plural($findings->count()) . ' in ' . $packages->count() . ' ' . str('package')->plural($packages->count()) }}</span>
                        </div>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-2" data-pilot-review-actions>
                    @if ($githubReviewUrl)
                        <x-button :href="$githubReviewUrl" icon="{{ $task->pull_request_url ? 'lucide:git-pull-request' : 'lucide:git-compare' }}">
                            {{ $task->pull_request_url ? 'Review pull request' : 'Compare changes' }}
                        </x-button>
                    @endif
                    @if ($task->environment?->status === 'active' && $task->environment?->url)
                        <x-button variant="secondary" :href="$task->environment->url" icon="lucide:external-link">Open preview</x-button>
                    @endif
                    @can('update', $site)
                        @if ($task->state === \App\Enums\PilotTaskState::ReadyForReview && in_array($task->environment?->status, ['paused', 'failed'], true))
                            <form method="POST" action="{{ route('security-updates.start', [$site->slug, $task]) }}">
                                @csrf
                                <x-button variant="secondary" icon="lucide:play">Start preview</x-button>
                            </form>
                        @endif
                    @endcan
                    <x-pilot.run-actions size="md" :rerunVariant="$githubReviewUrl ? 'secondary' : 'primary'" :site="$site" :task="$task" />
                </div>
            </div>

            <ol class="mt-5 grid grid-cols-3 gap-x-2 gap-y-3 sm:grid-cols-6" data-pilot-progress
                data-poll-url="{{ route('security-updates.show', [$site->slug, $task]) }}" data-state="{{ $task->state->value }}"
                data-in-progress="{{ $task->isInProgress() ? '1' : '0' }}">
                @foreach ($progress as $stage)
                    <li class="flex flex-col gap-1.5" data-stage="{{ $stage['key'] }}" data-stage-status="{{ $stage['status'] }}"
                        title="{{ $stage['label'] }}{{ $stage['at'] ? ' · started ' . $stage['at']->toDayDateTimeString() : '' }}">
                        <span @class([
                            'h-1 rounded-full',
                            'bg-emerald-500' => $stage['status'] === 'done',
                            'bg-purple-600' => $stage['status'] === 'current',
                            'bg-amber-500' => $stage['status'] === 'stopped',
                            'bg-slate-200' => $stage['status'] === 'pending',
                        ])></span>
                        <span class="flex items-center gap-1.5 text-xs">
                            <x-pilot.stage-icon class="text-sm" :status="$stage['status']" />
                            <span class="{{ $stage['status'] === 'pending' ? 'text-slate-400' : 'font-medium text-slate-800' }}">{{ $stage['short'] }}</span>
                        </span>
                    </li>
                @endforeach
            </ol>
            @if ($activeStage)
                <p class="mt-2 text-xs text-slate-500">
                    {{ $activeStage['status'] === 'stopped' ? 'Stopped at' : 'Now' }}: {{ $activeStage['label'] }}
                    @if ($activeStage['at'])
                        · started {{ $activeStage['at']->diffForHumans() }}
                    @endif
                </p>
            @endif

            @if ($task->state === \App\Enums\PilotTaskState::Failed)
                <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">The last attempt failed. Lifna retries automatically (attempt
                    {{ $task->repair_attempts }} of
                    {{ \App\Models\PilotTask::MAX_REPAIR_ATTEMPTS }}).</p>
            @endif

            @if ($latestEvent)
                <details class="group mt-4 rounded-lg bg-slate-50 px-3 py-2 text-sm" data-pilot-latest>
                    <summary class="flex cursor-pointer list-none items-start gap-2 [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:activity" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                        <span class="min-w-0 flex-1">
                            <span class="text-xs text-slate-500">Latest activity · <span
                                    data-pilot-latest-at>{{ $latestEvent->created_at?->diffForHumans() }}</span></span>
                            <span class="mt-0.5 block whitespace-pre-line break-words text-slate-700 line-clamp-2 group-open:line-clamp-none"
                                data-pilot-latest-message>{{ $latestEvent->message }}</span>
                        </span>
                        <iconify-icon icon="lucide:chevron-down"
                            class="mt-0.5 flex-shrink-0 text-slate-400 transition-transform group-open:rotate-180"></iconify-icon>
                    </summary>
                </details>
            @endif

            <dl class="mt-4 grid gap-x-6 gap-y-2 border-t border-slate-100 pt-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div class="min-w-0">
                    <dt class="text-xs text-slate-500">Branch</dt>
                    <dd class="truncate font-mono text-xs" title="{{ $task->branch }}">{{ $task->branch ?: 'Not created yet' }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">CI</dt>
                    <dd>{{ str($task->ci_status ?: 'not started')->headline() }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Preview</dt>
                    <dd>
                        @if ($task->environment?->status === 'active' && $task->environment?->url)
                            <a class="text-purple-700 hover:text-purple-900" href="{{ $task->environment->url }}">Open environment</a>
                        @elseif ($task->environment)
                            {{ $task->environment->status === 'paused' ? 'Inactive' : str($task->environment->status)->headline() }}
                        @else
                            Not created
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Production</dt>
                    <dd>{{ $task->state === \App\Enums\PilotTaskState::Resolved ? 'Merged' : 'Not deployed' }}</dd>
                </div>
            </dl>
            @if ($task->environment && $task->environment->status !== 'active')
                <p class="mt-3 text-xs text-slate-500">Previews stay inactive after preparation. You can review and merge the code without starting a preview.
                </p>
            @endif
        </x-card>

        <x-card title="Advisories" padding="p-0" data-pilot-advisories>
            @if ($findings->isEmpty())
                <p class="px-5 pb-5 text-sm text-slate-500">No advisories are linked to this run.</p>
            @else
                <ul class="divide-y divide-slate-100 border-t border-slate-100">
                    @foreach ($packages as $package => $packageFindings)
                        @php($first = $packageFindings->first())
                        <li class="grid gap-2 px-5 py-3 text-sm sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)] sm:items-start"
                            data-pilot-package="{{ $package }}">
                            <div class="min-w-0">
                                <p class="truncate font-mono text-xs font-semibold text-slate-900" title="{{ $package }}">{{ $package }}</p>
                                <p class="text-xs text-slate-500">
                                    @if ($first->installed_version)
                                        {{ $first->installed_version }} →
                                    @endif
                                    {{ $first->fixed_version ?: 'Update not applied yet' }}
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($packageFindings as $finding)
                                    @php($tone = $severityTones[$finding->normalisedSeverity()] ?? 'neutral')
                                    @if ($finding->advisory_url)
                                        <a href="{{ $finding->advisory_url }}" title="{{ $finding->shortTitle() }}" class="hover:opacity-80">
                                            <x-badge class="!px-2 !py-0.5" :tone="$tone">{{ $finding->advisory_id }}</x-badge>
                                        </a>
                                    @else
                                        <x-badge class="!px-2 !py-0.5" :tone="$tone"
                                            title="{{ $finding->shortTitle() }}">{{ $finding->advisory_id }}</x-badge>
                                    @endif
                                @endforeach
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <x-card title="Review details" padding="p-0">
            <div class="divide-y divide-slate-100 border-t border-slate-100">
                <details class="group" data-pilot-code-changes>
                    <summary class="flex cursor-pointer list-none items-center gap-3 px-5 py-3 text-sm hover:bg-slate-50 [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:file-diff" class="text-slate-500"></iconify-icon>
                        <span class="flex-1 font-medium text-slate-900">Code changes</span>
                        @if ($codeChanges?->reference_url)
                            <a class="inline-flex items-center gap-1 text-xs font-semibold text-purple-700 hover:text-purple-900"
                                href="{{ $codeChanges->reference_url }}">
                                <iconify-icon icon="lucide:git-compare"></iconify-icon> View full diff
                            </a>
                        @endif
                        <iconify-icon icon="lucide:chevron-down" class="text-slate-400 transition-transform group-open:rotate-180"></iconify-icon>
                    </summary>
                    <div class="px-5 pb-4">
                        @if ($codeChanges)
                            <pre class="max-h-80 overflow-auto rounded-lg bg-slate-950 p-4 text-xs leading-5 text-slate-100">{{ $codeChanges->output }}</pre>
                        @else
                            <p class="text-sm text-slate-500">Code change summary has not been captured yet.</p>
                        @endif
                    </div>
                </details>
                <details class="group" data-pilot-config-changes @if (in_array($configChanges?->status, ['needs_review', 'failed', 'error'], true)) open @endif>
                    <summary class="flex cursor-pointer list-none items-center gap-3 px-5 py-3 text-sm hover:bg-slate-50 [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:settings-2" class="text-slate-500"></iconify-icon>
                        <span class="flex-1 font-medium text-slate-900">Drupal config changes</span>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusPill($configChanges?->status) }}">
                            {{ $configChanges ? str($configChanges->status)->headline() : 'Not run' }}
                        </span>
                        <iconify-icon icon="lucide:chevron-down" class="text-slate-400 transition-transform group-open:rotate-180"></iconify-icon>
                    </summary>
                    <div class="px-5 pb-4">
                        <p class="mb-2 text-xs text-slate-500">Lifna checks whether the dependency update leaves active configuration different from exported
                            config.</p>
                        @if ($configChanges)
                            <pre class="max-h-80 overflow-auto rounded-lg bg-slate-50 p-4 text-xs leading-5 text-slate-700">{{ $configChanges->output }}</pre>
                        @else
                            <p class="text-sm text-slate-500">Drupal config change check has not run yet.</p>
                        @endif
                    </div>
                </details>
                <details class="group" data-pilot-validation @if ($failedChecks > 0) open @endif>
                    <summary class="flex cursor-pointer list-none items-center gap-3 px-5 py-3 text-sm hover:bg-slate-50 [&::-webkit-details-marker]:hidden">
                        <iconify-icon icon="lucide:list-checks" class="text-slate-500"></iconify-icon>
                        <span class="flex-1 font-medium text-slate-900">Validation</span>
                        <span class="text-xs text-slate-500">
                            @if ($checks->isEmpty())
                                Not started
                            @else
                                {{ $checks->where('status', 'passed')->count() }} of {{ $checks->count() }} passed
                                @if ($failedChecks > 0)
                                    · <span class="font-semibold text-rose-700">{{ $failedChecks }} failed</span>
                                @endif
                                @if ($reviewChecks > 0)
                                    · <span class="font-semibold text-amber-800">{{ $reviewChecks }} to review</span>
                                @endif
                            @endif
                        </span>
                        <iconify-icon icon="lucide:chevron-down" class="text-slate-400 transition-transform group-open:rotate-180"></iconify-icon>
                    </summary>
                    <div class="px-5 pb-4">
                        @forelse ($checks as $validation)
                            <div class="flex items-center justify-between gap-3 border-b border-slate-100 py-2 text-sm last:border-0">
                                <span>{{ $validation->name ?: str($validation->type)->headline() }}</span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusPill($validation->status) }}">{{ str($validation->status)->headline() }}</span>
                            </div>
                        @empty
                            <p class="text-sm text-slate-500">Validation has not started.</p>
                        @endforelse
                    </div>
                </details>
            </div>
        </x-card>

        @if ($task->isInProgress())
            <script>
                (() => {
                    const progress = document.querySelector('[data-pilot-progress]');
                    if (!progress) return;
                    const poll = async () => {
                        try {
                            const response = await fetch(progress.dataset.pollUrl, {
                                headers: {
                                    Accept: 'application/json'
                                },
                                cache: 'no-store'
                            });
                            if (response.ok) {
                                const data = await response.json();
                                if (data.state !== progress.dataset.state) {
                                    window.location.reload();
                                    return;
                                }
                                if (data.latest_event) {
                                    const message = document.querySelector('[data-pilot-latest-message]');
                                    const at = document.querySelector('[data-pilot-latest-at]');
                                    if (message) message.textContent = data.latest_event.message;
                                    if (at) at.textContent = new Date(data.latest_event.at).toLocaleTimeString();
                                }
                            }
                        } catch (error) {}
                        setTimeout(poll, 10000);
                    };
                    setTimeout(poll, 10000);
                })();
            </script>
        @endif
    </div>
</x-app-layout>
