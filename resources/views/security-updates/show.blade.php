<x-app-layout :title="'Security update run · ' . $site->name" :currentSite="$site">
    @php
        $state = \App\Enums\PilotTaskState::class;
        $advisoryCount = $task->advisoryFindings()->count();
        $packageCount = $task->advisoryFindings()->pluck('package')->unique()->count();
        $codeChanges = $task->validations->firstWhere('type', 'code_changes');
        $configChanges = $task->validations->firstWhere('type', 'config_changes');
        $checks = $task->validations->reject(fn($validation) => in_array($validation->type, ['code_changes', 'config_changes'], true));
        $failedChecks = $checks->whereIn('status', ['failed', 'error'])->count();
        $reviewChecks = $checks->where('status', 'needs_review')->count();
        $githubReviewUrl = $task->pull_request_url ?: $task->githubCompareUrl();
        $latestEvent = $task->events->sortByDesc('id')->first();
        $progress = collect($task->progress());
        $at = $progress->search(fn($stage) => in_array($stage['status'], ['current', 'stopped'], true));
        $stage = $at === false ? null : $progress[$at];
        $awaitsRelease = $task->awaitsRelease();
        $needsYou = in_array($task->state, [$state::ReadyForReview, $state::NeedsReview], true);
        $testCopyUrl = $task->environment?->status === 'active' ? $task->environment->url : null;
        $statusTones = ['passed' => 'success', 'needs_review' => 'warning', 'failed' => 'danger', 'error' => 'danger'];
        $statusWord = fn(?string $status): string => $status ? str($status)->replace('_', ' ')->ucfirst()->toString() : 'Not run';

        [$tone, $headline, $explanation] = match ($task->state) {
            $state::ReadyForReview => ['success', 'Ready for review', 'The update passed its checks. Review and merge it on GitHub, then deploy Production.'],
            $state::NeedsReview => $awaitsRelease
                ? [
                    'warning',
                    'Waiting for a release',
                    'There is nothing to fix on this site yet. Lifna won\'t try again by itself, so rerun this once the release below is out.',
                ]
                : ['danger', 'Blocked, and needs you to look at it', 'Lifna won\'t try again by itself. Fix the cause below, then rerun it.'],
            $state::Failed => [
                'warning',
                'Failed, and will be tried again',
                'Lifna will try again by itself. ' . $task->repair_attempts . ' of ' . \App\Models\PilotTask::MAX_REPAIR_ATTEMPTS . ' attempts used.',
            ],
            $state::Resolved => ['success', 'Merged', 'Production gets the update with its next deploy.'],
            $state::Cancelled => ['neutral', 'Cancelled', 'These vulnerabilities stay open until you rerun this or the next audit starts a new run.'],
            $state::Superseded => ['neutral', 'Superseded by a newer run', null],
            default => ['running', $task->state->label(), 'Nothing for you to do yet. This page updates by itself.'],
        };
        $stopReason = match ($task->state) {
            $state::NeedsReview => $task->needsReviewReason(),
            $state::Failed => $latestEvent?->message,
            default => null,
        };
        $subtitle =
            $advisoryCount > 0
                ? 'Fixes ' .
                    $advisoryCount .
                    ' ' .
                    Str::plural('advisory', $advisoryCount) .
                    ' in ' .
                    $packageCount .
                    ' ' .
                    Str::plural('package', $packageCount) .
                    ($severityMix !== '' ? ': ' . $severityMix : '') .
                    '.'
                : 'No advisories are linked to this run.';
        $breadcrumbs = [
            ['label' => 'Sites', 'url' => route('sites.index')],
            ['label' => $site->name, 'url' => route('sites.show', $site->slug)],
            ['label' => 'Security', 'url' => route('security-updates.index', $site->slug)],
            ['label' => 'Run #' . $task->id],
        ];
    @endphp
    <x-page-header :title="'Security update run #' . $task->id" :subtitle="$subtitle" :breadcrumbs="$breadcrumbs">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2" data-pilot-review-actions>
                <x-pilot.run-actions size="md" rerunVariant="{{ $task->state === $state::NeedsReview && !$awaitsRelease ? 'primary' : 'secondary' }}"
                    :site="$site" :task="$task" />
                @if ($testCopyUrl)
                    <x-lifna::button variant="secondary" :href="$testCopyUrl" icon="lucide:external-link" target="_blank" rel="noopener">Open preview</x-lifna::button>
                @endif
                @can('update', $site)
                    @if ($task->state === $state::ReadyForReview && in_array($task->environment?->status, ['paused', 'failed'], true))
                        <form method="POST" action="{{ route('security-updates.start', [$site->slug, $task]) }}">
                            @csrf
                            <x-lifna::button variant="secondary" icon="lucide:play" type="submit">Start preview</x-lifna::button>
                        </form>
                    @endif
                @endcan
                @if ($githubReviewUrl)
                    <x-lifna::button :variant="$task->state === $state::ReadyForReview ? 'primary' : 'secondary'" :href="$githubReviewUrl" :icon="$task->pull_request_url ? 'lucide:git-pull-request' : 'lucide:git-compare'" target="_blank"
                        rel="noopener">{{ $task->pull_request_url ? 'Review pull request' : 'Compare changes' }}</x-lifna::button>
                @endif
            </div>
        </x-slot:actions>
    </x-page-header>

    <div class="space-y-8">
        <section aria-labelledby="run-status-h" class="rounded-card border border-line bg-surface shadow-surface" data-pilot-summary>
            <div class="p-4 sm:p-5">
                <h2 id="run-status-h" class="flex items-center gap-2 text-base font-semibold text-fg">
                    <x-lifna::status-dot size="lg" :tone="$tone" :label="$task->state->label()" />{{ $headline }}
                </h2>
                @if ($explanation)
                    <p class="mt-1 text-fg-muted">{{ $explanation }}</p>
                @endif

                <div class="mt-5" data-pilot-progress data-poll-url="{{ route('security-updates.show', [$site->slug, $task]) }}"
                    data-state="{{ $task->state->value }}" data-in-progress="{{ $task->isInProgress() ? '1' : '0' }}">
                    {{-- Six labels don't fit across a phone, where the line below names the step instead. --}}
                    <x-lifna::steps class="max-sm:hidden" :steps="$progress->pluck('short')->all()" :current="$at === false ? $progress->count() : $at" :failed="$stage !== null && $stage['status'] === 'stopped'" label="Run progress" />
                    <x-lifna::steps class="sm:hidden" :labels="false" :steps="$progress->pluck('short')->all()" :current="$at === false ? $progress->count() : $at" :failed="$stage !== null && $stage['status'] === 'stopped'" label="Run progress" />
                </div>
                @if ($stage)
                    <p class="mt-3 text-xs text-fg-muted" data-pilot-stage="{{ $stage['status'] }}">
                        {{ ($stage['status'] === 'stopped' ? 'Stopped at step ' : 'Step ') . ($at + 1) . ' of ' . $progress->count() . ' · ' . $stage['label'] . ($stage['at'] ? ' · started ' . $stage['at']->diffForHumans() : '') }}
                    </p>
                @endif

                @if ($stopReason)
                    <x-lifna::alert :tone="$task->state === $state::NeedsReview && !$awaitsRelease ? 'danger' : 'warning'" title="Why it stopped" :live="false" class="mt-4" data-pilot-stop-reason>
                        <p class="whitespace-pre-line break-words" data-pilot-latest-message>{{ $stopReason }}</p>
                    </x-lifna::alert>
                @elseif ($latestEvent && !$needsYou)
                    <div class="mt-4 border-t border-line pt-4" data-pilot-latest>
                        <p class="text-xs text-fg-muted">Latest update · <span data-pilot-latest-at>{{ $latestEvent->created_at?->diffForHumans() }}</span></p>
                        <p class="mt-1 whitespace-pre-line break-words text-fg" data-pilot-latest-message>{{ $latestEvent->message }}</p>
                    </div>
                @endif
            </div>

            <dl class="grid gap-x-6 gap-y-3 border-t border-line p-4 sm:grid-cols-2 sm:px-5 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))]">
                <div class="min-w-0">
                    <dt class="text-xs text-fg-muted">Branch</dt>
                    <dd class="mt-0.5 break-all font-mono text-xs leading-5 text-fg">{{ $task->branch ?: 'Not created yet' }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">GitHub checks</dt>
                    <dd class="mt-0.5 text-fg">{{ str($task->ci_status ?: 'not started')->replace('_', ' ')->ucfirst() }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Preview</dt>
                    <dd class="mt-0.5 text-fg">
                        {{ match (true) {
                            !$task->environment => 'Not created',
                            $task->environment->status === 'active' => 'Running',
                            $task->environment->status === 'paused' => 'Inactive',
                            default => str($task->environment->status)->headline()->toString(),
                        } }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Production</dt>
                    <dd class="mt-0.5 text-fg">{{ $task->state === $state::Resolved ? 'Merged, deploy to apply' : 'Not changed' }}</dd>
                </div>
            </dl>
            @if ($task->state === $state::ReadyForReview && $task->environment && $task->environment->status !== 'active')
                <p class="border-t border-line px-4 py-3 text-xs text-fg-muted sm:px-5">The preview is paused to save resources. You can review and merge
                    without
                    starting it.</p>
            @endif
        </section>

        @if ($majorUpgrades = $task->majorUpgrades())
            <x-lifna::alert tone="warning" :live="false" title="Major version upgrade: review carefully" data-major-upgrade>
                <p>Only a new major version fixes {{ count($majorUpgrades) === 1 ? 'this package' : 'these packages' }}. Read the upgrade notes and test what
                    uses
                    {{ count($majorUpgrades) === 1 ? 'it' : 'them' }}. Lifna will not merge this automatically.</p>
                <ul class="mt-2 space-y-1">
                    @foreach ($majorUpgrades as $upgrade)
                        <li class="break-words font-mono text-xs text-fg">{{ $upgrade }}</li>
                    @endforeach
                </ul>
            </x-lifna::alert>
        @endif

        @if ($packages !== [])
            <section aria-labelledby="run-packages-h" data-pilot-advisories>
                <h2 id="run-packages-h" class="mb-3 text-sm font-semibold text-fg">Packages in this update</h2>
                <x-security.packages :rows="$packages" caption="Packages in this update, most severe first" />
            </section>
        @endif

        <section aria-labelledby="run-details-h">
            <h2 id="run-details-h" class="mb-3 text-sm font-semibold text-fg">Changes and checks</h2>
            <div class="space-y-3">
                <x-lifna::disclosure title="Code changes" data-pilot-code-changes :summary="$codeChanges ? 'The files this update touches' : 'Not captured yet'">
                    @if ($codeChanges?->reference_url)
                        <x-slot:aside>
                            <x-lifna::link :href="$codeChanges->reference_url" :external="true" class="text-xs">View full diff</x-lifna::link>
                        </x-slot:aside>
                    @endif
                    <div class="p-4 sm:px-5">
                        @if ($codeChanges)
                            <x-lifna::log-viewer :log="(string) $codeChanges->output" source="Code changes" filename="code-changes.diff" max-height="max-h-80" highlight="none"
                                :line-numbers="false" />
                        @else
                            <p class="text-fg-muted">Code change summary has not been captured yet.</p>
                        @endif
                    </div>
                </x-lifna::disclosure>
                <x-lifna::disclosure title="Drupal config changes" data-pilot-config-changes :open="in_array($configChanges?->status, ['needs_review', 'failed', 'error'], true)"
                    summary="Whether the update changes exported configuration">
                    <x-slot:aside>
                        <x-lifna::badge :tone="$statusTones[$configChanges?->status] ?? 'neutral'">{{ $statusWord($configChanges?->status) }}</x-lifna::badge>
                    </x-slot:aside>
                    <div class="p-4 sm:px-5">
                        @if ($configChanges)
                            <x-lifna::log-viewer :log="(string) $configChanges->output" source="Drupal config check" filename="config-check.log" max-height="max-h-80" />
                        @else
                            <p class="text-fg-muted">Drupal config change check has not run yet.</p>
                        @endif
                    </div>
                </x-lifna::disclosure>
                <x-lifna::disclosure title="Checks" data-pilot-validation :open="$failedChecks > 0" :summary="$checks->isEmpty()
                    ? 'Not started'
                    : $checks->where('status', 'passed')->count() .
                        ' of ' .
                        $checks->count() .
                        ' passed' .
                        ($failedChecks > 0 ? ', ' . $failedChecks . ' failed' : '') .
                        ($reviewChecks > 0 ? ', ' . $reviewChecks . ' to review' : '')">
                    @if ($checks->isEmpty())
                        <p class="p-4 text-fg-muted sm:px-5">Checks run after the packages are updated.</p>
                    @else
                        <ul class="divide-y divide-line">
                            @foreach ($checks as $validation)
                                <li class="flex items-center justify-between gap-3 px-4 py-2.5 sm:px-5">
                                    <span class="min-w-0 break-words text-fg">{{ $validation->name ?: str($validation->type)->headline() }}</span>
                                    <x-lifna::badge :tone="$statusTones[$validation->status] ?? 'neutral'">{{ $statusWord($validation->status) }}</x-lifna::badge>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-lifna::disclosure>
            </div>
        </section>

        @if ($task->isInProgress())
            <script @if (\Illuminate\Support\Facades\Vite::cspNonce()) nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" @endif>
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
                        window.lifnaWhenAwake(poll, 10000);
                    };
                    window.lifnaWhenAwake(poll, 10000);
                })();
            </script>
        @endif
    </div>
</x-app-layout>
